<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Modelos\HistorialCasoRevision;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mantiene el índice casos_revision a partir de lo que reportan las fuentes (eventos outbox o conciliación).
 * Todas las operaciones son idempotentes: aplicar dos veces la misma fotografía no cambia nada.
 *
 *  - pendiente y sin caso        → crea el caso (abierto, vence_en = ocurrido_en + SLA).
 *  - pendiente y caso vigente    → actualiza los datos visibles si cambiaron.
 *  - pendiente y caso resuelto   → lo reabre (el origen volvió a quedar pendiente).
 *  - no pendiente y caso vigente → lo cierra como resuelto_en_origen (se atendió en el dominio dueño).
 *  - caso descartado             → no se toca (decisión final de la mesa de control).
 */
final class IndiceCasosRevision
{
    public const EVENTO_CREADO = 'revisiones.caso_creado';

    public const EVENTO_CERRADO = 'revisiones.caso_cerrado';

    public function __construct(
        private readonly RegistroFuentesRevision $fuentes,
        private readonly PoliticasSla $sla,
        private readonly Outbox $outbox,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * Vuelve a leer la fuente y aplica su fotografía.
     *
     * @return string creado | actualizado | reabierto | cerrado | sin_cambios
     */
    public function sincronizar(FuenteCasosRevision $fuente, string $fuenteUuid, ?int $actorId = null): string
    {
        $foto = $fuente->caso($fuenteUuid);
        if ($foto !== null) {
            return $this->registrar($fuente, $foto, $actorId);
        }

        return DB::transaction(function () use ($fuente, $fuenteUuid, $actorId): string {
            $caso = CasoRevision::query()->where('tipo', $fuente->tipo())->where('fuente_uuid', $fuenteUuid)->lockForUpdate()->first();
            if ($caso === null || ! $caso->estado->vigente()) {
                return 'sin_cambios';
            }
            $this->cerrarEnOrigen($caso, $actorId, 'fuente_inexistente');

            return 'cerrado';
        });
    }

    /** @return string creado | actualizado | reabierto | cerrado | sin_cambios */
    public function registrar(FuenteCasosRevision $fuente, CasoFuente $foto, ?int $actorId = null): string
    {
        return DB::transaction(function () use ($fuente, $foto, $actorId): string {
            $ahora = CarbonImmutable::now();
            /** @var CasoRevision|null $caso */
            $caso = CasoRevision::query()->where('tipo', $fuente->tipo())->where('fuente_uuid', $foto->fuenteUuid)->lockForUpdate()->first();

            if ($caso === null) {
                if (! $foto->pendiente) {
                    return 'sin_cambios';
                }
                $politica = $this->sla->de($fuente);
                if (! $politica['activa']) {
                    return 'sin_cambios';
                }

                $insertado = DB::selectOne(
                    "INSERT INTO casos_revision (uuid, empresa_id, tipo, fuente_uuid, sucursal_id, ruta_id, monto, prioridad, motivo, resumen, generado_por, involucrados, ocurrido_en, estado, vence_en, referencias, sincronizado_en, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, 'abierto', ?, ?::jsonb, ?, ?, ?)
                     ON CONFLICT (empresa_id, tipo, fuente_uuid) DO NOTHING RETURNING id",
                    [
                        (string) Str::uuid7(), $this->contexto->idRequerido(), $fuente->tipo(), $foto->fuenteUuid, $foto->sucursalId, $foto->rutaId,
                        $foto->monto === null ? null : (string) $foto->monto, $politica['prioridad'] ?? self::prioridad($foto->prioridad),
                        mb_substr($foto->motivo, 0, 80), mb_substr($foto->resumen, 0, 300), $foto->generadoPor,
                        json_encode(array_values(array_diff($foto->excluidosDeResolver(), [$foto->generadoPor])), JSON_THROW_ON_ERROR),
                        $foto->ocurridoEn, $foto->ocurridoEn->addHours($politica['horas_atencion']),
                        json_encode((object) $foto->referencias, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $ahora, $ahora, $ahora,
                    ]
                );
                if ($insertado === null) {
                    return 'sin_cambios'; // otra transacción lo creó al mismo tiempo
                }
                /** @var CasoRevision $caso */
                $caso = CasoRevision::query()->findOrFail((int) $insertado->id);
                $this->historial($caso, 'creado', null, $actorId, ['motivo' => $caso->motivo]);
                $this->outbox->registrar(self::EVENTO_CREADO, 'caso_revision', $caso->id, [
                    'caso_uuid' => $caso->uuid, 'tipo' => $caso->tipo, 'fuente_uuid' => $caso->fuente_uuid, 'sucursal_id' => $caso->sucursal_id,
                    'monto' => $caso->monto === null ? null : (string) $caso->monto, 'vence_en' => $caso->vence_en->toIso8601String(),
                ]);

                return 'creado';
            }

            if ($caso->estado === EstadoCasoRevision::Descartado) {
                $caso->forceFill(['sincronizado_en' => $ahora])->save();

                return 'sin_cambios';
            }

            if (! $foto->pendiente) {
                if (! $caso->estado->vigente()) {
                    $caso->forceFill(['sincronizado_en' => $ahora])->save();

                    return 'sin_cambios';
                }
                $this->cerrarEnOrigen($caso, $actorId, 'atendido_en_origen');

                return 'cerrado';
            }

            $datos = [
                'sucursal_id' => $foto->sucursalId,
                'ruta_id' => $foto->rutaId,
                'monto' => $foto->monto === null ? null : (string) $foto->monto,
                'motivo' => mb_substr($foto->motivo, 0, 80),
                'resumen' => mb_substr($foto->resumen, 0, 300),
                'referencias' => $foto->referencias,
                'generado_por' => $foto->generadoPor,
                'involucrados' => array_values(array_diff($foto->excluidosDeResolver(), [$foto->generadoPor])),
            ];
            $cambios = array_keys(array_filter($datos, fn ($v, $k) => self::distinto($caso, $k, $v), ARRAY_FILTER_USE_BOTH));

            if ($caso->estado === EstadoCasoRevision::Resuelto) {
                $politica = $this->sla->de($fuente);
                $anterior = $caso->estado;
                $caso->forceFill($datos + [
                    'estado' => EstadoCasoRevision::Abierto, 'asignado_a' => null, 'asignado_en' => null,
                    'resuelto_por' => null, 'resuelto_en' => null, 'accion_resolucion' => null,
                    'ocurrido_en' => $ahora, 'vence_en' => $ahora->addHours($politica['horas_atencion']),
                    'nivel_escalamiento' => 0, 'escalado_en' => null, 'sincronizado_en' => $ahora,
                ])->save();
                $this->historial($caso, 'reabierto', $anterior, $actorId, ['motivo' => $caso->motivo]);

                return 'reabierto';
            }

            $caso->forceFill(($cambios === [] ? [] : $datos) + ['sincronizado_en' => $ahora])->save();
            if ($cambios !== []) {
                $this->historial($caso, 'actualizado', $caso->estado, $actorId, ['campos' => $cambios]);

                return 'actualizado';
            }

            return 'sin_cambios';
        });
    }

    /**
     * Reconstruye el índice de la empresa en contexto: registra todos los pendientes de cada fuente y cierra
     * los casos vigentes cuyo origen ya no está pendiente. Idempotente (volver a ejecutarla no cambia nada).
     *
     * @param  list<string>|null  $tipos
     * @return array<string, array<string, int>> conteos por tipo
     */
    public function conciliar(?array $tipos = null): array
    {
        $resumen = [];
        foreach ($this->fuentes->todas() as $tipo => $fuente) {
            if ($tipos !== null && ! in_array($tipo, $tipos, true)) {
                continue;
            }
            $conteo = ['creado' => 0, 'actualizado' => 0, 'reabierto' => 0, 'cerrado' => 0, 'sin_cambios' => 0];
            $vistos = [];
            foreach ($fuente->pendientes(new FiltroCasosFuente) as $foto) {
                $vistos[$foto->fuenteUuid] = true;
                $conteo[$this->registrar($fuente, $foto)]++;
            }
            $vigentes = CasoRevision::query()->where('tipo', $tipo)->whereIn('estado', EstadoCasoRevision::vigentes())
                ->lazyById(500, 'id')->map(fn (CasoRevision $c) => $c->fuente_uuid);
            foreach ($vigentes as $uuid) {
                if (! isset($vistos[$uuid])) {
                    $conteo[$this->sincronizar($fuente, $uuid)]++;
                }
            }
            $resumen[$tipo] = $conteo;
        }

        return $resumen;
    }

    /**
     * @param  array<string, mixed>|null  $datos
     */
    public function historial(CasoRevision $caso, string $evento, ?EstadoCasoRevision $anterior, ?int $usuarioId, ?array $datos = null): void
    {
        HistorialCasoRevision::query()->create([
            'caso_id' => $caso->id,
            'evento' => $evento,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $caso->estado->value,
            'usuario_id' => $usuarioId,
            'datos' => $datos,
            'ocurrido_en' => CarbonImmutable::now(),
        ]);
    }

    /** Cierra un caso vigente porque el origen ya no está pendiente. Con el caso bloqueado por el llamador. */
    public function cerrarEnOrigen(CasoRevision $caso, ?int $actorId, string $codigo, ?string $accion = null): void
    {
        $anterior = $caso->estado;
        $ahora = CarbonImmutable::now();
        $caso->forceFill([
            'estado' => EstadoCasoRevision::Resuelto,
            'resuelto_por' => $actorId,
            'resuelto_en' => $ahora,
            'accion_resolucion' => $accion ?? 'resuelto_en_origen',
            'sincronizado_en' => $ahora,
        ])->save();
        $this->historial($caso, $accion === null ? 'resuelto_en_origen' : 'resuelto', $anterior, $actorId, ['codigo' => $codigo] + ($accion === null ? [] : ['accion' => $accion]));
        $this->outbox->registrar(self::EVENTO_CERRADO, 'caso_revision', $caso->id, [
            'caso_uuid' => $caso->uuid, 'tipo' => $caso->tipo, 'fuente_uuid' => $caso->fuente_uuid, 'estado' => $caso->estado->value,
            'accion' => $caso->accion_resolucion, 'resuelto_por_id' => $actorId,
        ]);
    }

    private static function prioridad(int $p): int
    {
        return max(1, min(3, $p));
    }

    private static function distinto(CasoRevision $caso, string $campo, mixed $valor): bool
    {
        $actual = $caso->getAttribute($campo);
        if ($campo === 'monto') {
            return ($actual === null ? null : (string) $actual) !== $valor;
        }
        if ($campo === 'involucrados') {
            $a = array_map('intval', (array) $actual);
            $b = array_map('intval', (array) $valor);
            sort($a);
            sort($b);

            return $a !== $b;
        }
        if ($campo === 'referencias') {
            $a = (array) $actual;
            $b = (array) $valor;
            ksort($a);
            ksort($b);

            return $a !== $b;
        }

        return $actual !== $valor;
    }
}
