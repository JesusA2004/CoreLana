<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Trabajos\AplicarOperacionesOffline;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recepción de lotes de operaciones offline (ADR 0006: recibir siempre, validar después, nunca descartar).
 *
 * 1. Cada operación se persiste PRIMERO, en su propia transacción corta, con INSERT … ON CONFLICT DO NOTHING por
 *    (empresa, dispositivo, uuid_cliente): una operación defectuosa nunca hace perder a las demás y un reenvío nunca
 *    duplica.
 * 2. Reenvío del mismo uuid_cliente con el mismo contenido ⇒ se devuelve el resultado guardado (sin re-aplicar).
 *    Con contenido distinto ⇒ "conflicto": se conserva la original intacta y se audita.
 * 3. Las que siguen `recibida` (nuevas o reintentos) se aplican en línea si el lote es pequeño, o en la cola
 *    `sincronizacion` (respuesta `recibida`; el dispositivo consulta después /operaciones/estado).
 * Solo se rechaza (sin persistir) un sobre sin uuid_cliente/tipo válidos: sin llave no hay idempotencia posible.
 */
final class ReceptorOperaciones
{
    /** @var array<string, list<string>> */
    public const REGLAS_SOBRE = [
        'uuid_cliente' => ['required', 'uuid'],
        'tipo' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
        'capturado_en' => ['required', 'date'],
        'secuencia' => ['nullable', 'integer', 'min:0'],
        'agrupador' => ['nullable', 'string', 'max:100'],
        'carga' => ['present', 'array'],
    ];

    public function __construct(
        private readonly EstadoDispositivos $estados,
        private readonly ResolutorSucursalesOperativas $sucursales,
        private readonly AplicadorOperaciones $aplicador,
        private readonly ConfiguracionSincronizacion $config,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  list<mixed>  $operaciones
     * @return list<array<string, mixed>> un acuse por operación, en el orden recibido
     */
    public function recibir(User $usuario, Dispositivo $dispositivo, array $operaciones, ?string $loteUuid): array
    {
        $estado = $this->estados->asegurar($dispositivo);
        $ahora = CarbonImmutable::now();
        $sucursalId = $this->sucursalSegura($usuario);

        /** @var array<int, array{operacion: OperacionOffline|null, repetida: bool, conflicto: bool, errores: array<string, mixed>|null, uuid_cliente: mixed}> $resultados */
        $resultados = [];

        foreach ($operaciones as $i => $op) {
            $op = is_array($op) ? $op : [];
            $validador = Validator::make($op, self::REGLAS_SOBRE);

            if ($validador->fails()) {
                $resultados[$i] = ['operacion' => null, 'repetida' => false, 'conflicto' => false, 'errores' => $validador->errors()->toArray(), 'uuid_cliente' => $op['uuid_cliente'] ?? null];

                continue;
            }

            try {
                $resultados[$i] = ['uuid_cliente' => $op['uuid_cliente'], 'errores' => null]
                    + $this->persistir($usuario, $dispositivo, $op, $loteUuid, $sucursalId, $estado->desfase_reloj_segundos, $ahora);
            } catch (Throwable $e) {
                // Falla técnica al persistir (BD): no hay acuse ⇒ el dispositivo conserva y reintenta.
                report($e);
                $resultados[$i] = ['operacion' => null, 'repetida' => false, 'conflicto' => false, 'errores' => ['servidor' => ['No se pudo registrar; reintente.']], 'uuid_cliente' => $op['uuid_cliente']];
            }
        }

        $pendientes = [];
        foreach ($resultados as $r) {
            if ($r['operacion'] !== null && $r['operacion']->estado === EstadoOperacionOffline::Recibida && ! in_array($r['operacion']->id, $pendientes, true)) {
                $pendientes[] = $r['operacion']->id;
            }
        }

        $this->aplicarOEncolar($dispositivo->empresa_id, $pendientes);

        $estado->forceFill(['ultima_subida_en' => $ahora, 'ultimo_contacto_en' => $ahora])->save();

        $nuevas = collect($resultados)->filter(fn (array $r) => $r['operacion'] !== null && ! $r['repetida'])->count();
        if ($nuevas > 0) {
            DB::transaction(fn () => $this->auditoria->registrar('sincronizacion.operaciones.recibidas', $dispositivo, null, null, [
                'lote_uuid' => $loteUuid, 'recibidas' => count($operaciones), 'nuevas' => $nuevas,
            ]));
        }

        $refrescadas = OperacionOffline::query()->whereIn('id', collect($resultados)->pluck('operacion')->filter()->map(fn (OperacionOffline $o) => $o->id)->all())
            ->get()->keyBy('id');

        $acuses = [];
        foreach ($resultados as $r) {
            if ($r['operacion'] === null) {
                $acuses[] = [
                    'uuid_cliente' => is_string($r['uuid_cliente']) ? $r['uuid_cliente'] : null,
                    'estado' => isset($r['errores']['servidor']) ? 'error_temporal' : 'rechazada_formato',
                    'errores' => $r['errores'],
                ];

                continue;
            }

            /** @var OperacionOffline $operacion */
            $operacion = $refrescadas[$r['operacion']->id];
            $acuse = $operacion->acuse($r['repetida']);
            if ($r['conflicto']) {
                $acuse['conflicto'] = ['codigo' => 'uuid_reutilizado', 'mensaje' => 'El uuid_cliente ya se registró con otro contenido; se conserva el original.'];
            }
            $acuses[] = $acuse;
        }

        return $acuses;
    }

    /**
     * @param  list<int>  $ids
     */
    public function aplicarOEncolar(int $empresaId, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        if (count($ids) <= $this->config->entero($empresaId, 'sincronizacion.lote.max_en_linea')) {
            $this->aplicador->aplicarVarias($ids);

            return;
        }

        foreach (array_chunk($ids, 50) as $lote) {
            AplicarOperacionesOffline::dispatch($empresaId, $lote);
        }
    }

    /**
     * @param  array<string, mixed>  $op
     * @return array{operacion: OperacionOffline, repetida: bool, conflicto: bool}
     */
    private function persistir(User $usuario, Dispositivo $dispositivo, array $op, ?string $loteUuid, ?int $sucursalId, ?int $desfase, CarbonImmutable $ahora): array
    {
        $uuidCliente = strtolower((string) $op['uuid_cliente']);
        $capturado = CarbonImmutable::parse((string) $op['capturado_en'])->utc();
        /** @var array<string, mixed> $carga */
        $carga = (array) $op['carga'];
        $secuencia = isset($op['secuencia']) ? (int) $op['secuencia'] : null;
        $agrupador = isset($op['agrupador']) ? (string) $op['agrupador'] : null;
        $hash = Idempotencia::hash([
            'tipo' => (string) $op['tipo'],
            'capturado_en' => $capturado->format('Y-m-d\TH:i:s.u\Z'),
            'carga' => $carga,
            'secuencia' => $secuencia,
            'agrupador' => $agrupador,
        ]);

        return DB::transaction(function () use ($usuario, $dispositivo, $op, $loteUuid, $sucursalId, $desfase, $ahora, $uuidCliente, $capturado, $carga, $secuencia, $agrupador, $hash): array {
            $insertada = DB::selectOne(
                'INSERT INTO operaciones_offline
                    (uuid, empresa_id, dispositivo_id, usuario_id, sucursal_id, uuid_cliente, tipo, carga, hash_carga, secuencia, agrupador,
                     lote_uuid, capturado_en, recibido_en, desfase_reloj_segundos, estado, observaciones, referencias, intentos, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, 0, ?, ?)
                 ON CONFLICT (empresa_id, dispositivo_id, uuid_cliente) DO NOTHING
                 RETURNING id',
                [
                    (string) Str::uuid7(), $dispositivo->empresa_id, $dispositivo->id, $usuario->id, $sucursalId, $uuidCliente, (string) $op['tipo'],
                    json_encode($carga === [] ? new \stdClass : $carga, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                    $hash, $secuencia, $agrupador, $loteUuid, $capturado, $ahora, $desfase, EstadoOperacionOffline::Recibida->value, '[]', '{}', $ahora, $ahora,
                ]
            );

            if ($insertada !== null) {
                return ['operacion' => OperacionOffline::query()->findOrFail((int) $insertada->id), 'repetida' => false, 'conflicto' => false];
            }

            $existente = OperacionOffline::query()->where('dispositivo_id', $dispositivo->id)->where('uuid_cliente', $uuidCliente)->firstOrFail();
            $conflicto = ! hash_equals($existente->hash_carga, $hash);

            if ($conflicto) {
                DB::table('intentos_operacion_offline')->insert([
                    'empresa_id' => $existente->empresa_id,
                    'operacion_offline_id' => $existente->id,
                    'numero' => $existente->intentos,
                    'resultado' => 'conflicto',
                    'estado_anterior' => $existente->estado->value,
                    'estado_nuevo' => $existente->estado->value,
                    'detalle' => json_encode(['codigo' => 'uuid_reutilizado', 'hash_recibido' => $hash], JSON_THROW_ON_ERROR),
                    'actor_id' => $usuario->id,
                    'ocurrido_en' => $ahora,
                ]);
                $this->auditoria->registrar('sincronizacion.operacion.conflicto_uuid', $existente, null, null, [
                    'uuid_cliente' => $uuidCliente, 'tipo' => $existente->tipo,
                ]);
            }

            return ['operacion' => $existente, 'repetida' => true, 'conflicto' => $conflicto];
        });
    }

    private function sucursalSegura(User $usuario): ?int
    {
        try {
            return $this->sucursales->principal($usuario);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
