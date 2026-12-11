<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Enums\EstadoBloqueFolio;
use App\Dominios\Sincronizacion\Excepciones\ErrorSincronizacion;
use App\Dominios\Sincronizacion\Modelos\BloqueFolioDispositivo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Bloques de folios de tickets en campo por dispositivo (ADR 0007), p. ej. "T-ORI-0042-000123".
 *
 * Reserva: Núcleo\Folios entrega de uno en uno; aquí se reserva un RANGO en la MISMA tabla secuencias_folios con
 * una sola sentencia atómica (INSERT … ON CONFLICT DO UPDATE SET ultimo_valor = ultimo_valor + N RETURNING), que
 * bloquea la fila de la serie hasta el fin de la transacción: reservas concurrentes se serializan y obtienen rangos
 * disjuntos. Serie "campo_<serie>", ámbito "disp:<uuid del dispositivo>". El contador solo avanza: lo liberado
 * (anulado) nunca se vuelve a entregar; el EXCLUDE de bloques_folio_dispositivo lo refuerza.
 *
 * Conciliación: el dispositivo reporta los folios usados; al cerrar, los no usados quedan anulados (conteo). Un uso
 * reportado después del cierre se acepta (nunca se pierde) marcado posterior_al_cierre.
 */
final class ServicioFoliosCampo
{
    public function __construct(
        private readonly EstadoDispositivos $estados,
        private readonly ResolutorSucursalesOperativas $sucursales,
        private readonly ConfiguracionSincronizacion $config,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * Reserva atómica de $cantidad números consecutivos. Debe llamarse dentro de una transacción.
     *
     * @return array{0: int, 1: int} [desde, hasta]
     */
    public static function reservarRango(int $empresaId, string $serie, string $ambito, string $prefijo, int $relleno, int $cantidad): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La reserva de folios debe hacerse dentro de una transacción.');
        }

        $ahora = CarbonImmutable::now();
        $fila = DB::selectOne(
            'INSERT INTO secuencias_folios (empresa_id, serie, ambito, prefijo, relleno, ultimo_valor, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (empresa_id, serie, ambito)
             DO UPDATE SET ultimo_valor = secuencias_folios.ultimo_valor + EXCLUDED.ultimo_valor, updated_at = EXCLUDED.updated_at
             RETURNING ultimo_valor',
            [$empresaId, $serie, $ambito, $prefijo, $relleno, $cantidad, $ahora, $ahora]
        );

        $hasta = (int) $fila->ultimo_valor;

        return [$hasta - $cantidad + 1, $hasta];
    }

    public function reservar(User $usuario, Dispositivo $dispositivo, string $serie, ?int $cantidad, ?int $jornadaId): BloqueFolioDispositivo
    {
        $empresaId = $dispositivo->empresa_id;
        if (! in_array($serie, $this->config->lista($empresaId, 'sincronizacion.folios.series'), true)) {
            throw new ErrorSincronizacion('serie_no_permitida', 'La serie de folios no está habilitada para campo.', 422, ['serie' => $serie]);
        }

        $cantidad ??= $this->config->entero($empresaId, 'sincronizacion.folios.tamano_bloque');
        $maximo = $this->config->entero($empresaId, 'sincronizacion.folios.max_bloque');
        if ($cantidad < 1 || $cantidad > $maximo) {
            throw new ErrorSincronizacion('cantidad_invalida', "La cantidad de folios debe estar entre 1 y {$maximo}.");
        }

        $estado = $this->estados->asegurar($dispositivo);
        $sucursalId = $this->sucursales->principal($usuario);
        $codigoSucursal = $sucursalId === null ? 'GEN' : (string) DB::table('sucursales')->where('id', $sucursalId)->value('codigo');
        $prefijo = mb_strtoupper(mb_substr($serie, 0, 1)).'-'.mb_strtoupper(mb_substr($codigoSucursal, 0, 10)).'-'.str_pad((string) $estado->numero_corto, 4, '0', STR_PAD_LEFT).'-';

        return DB::transaction(function () use ($usuario, $dispositivo, $serie, $cantidad, $jornadaId, $prefijo, $empresaId): BloqueFolioDispositivo {
            $this->estados->bloquear($dispositivo);

            $activos = BloqueFolioDispositivo::query()->where('dispositivo_id', $dispositivo->id)->where('serie', $serie)
                ->where('estado', EstadoBloqueFolio::Activo->value)->orderBy('id')->get();
            $maxActivos = $this->config->entero($empresaId, 'sincronizacion.folios.max_bloques_activos');

            if ($activos->count() >= $maxActivos) {
                throw new ErrorSincronizacion('bloques_activos_excedidos', 'El dispositivo ya tiene el máximo de bloques activos; reporte y cierre uno antes de reservar otro.', 409, [
                    'bloques' => $activos->map(fn (BloqueFolioDispositivo $b) => $b->aArreglo())->all(),
                ]);
            }

            $ambito = 'disp:'.$dispositivo->uuid;
            [$desde, $hasta] = self::reservarRango($empresaId, 'campo_'.$serie, $ambito, '', 6, $cantidad);

            $bloque = BloqueFolioDispositivo::query()->create([
                'dispositivo_id' => $dispositivo->id,
                'usuario_id' => $usuario->id,
                'jornada_id' => $jornadaId,
                'serie' => $serie,
                'ambito' => $ambito,
                'prefijo' => $prefijo,
                'relleno' => 6,
                'desde' => $desde,
                'hasta' => $hasta,
                'estado' => EstadoBloqueFolio::Activo,
                'reservado_en' => CarbonImmutable::now(),
            ]);

            $this->auditoria->registrar('sincronizacion.folios.bloque_reservado', $bloque, null, [
                'serie' => $serie, 'desde' => $desde, 'hasta' => $hasta, 'prefijo' => $prefijo,
            ]);

            return $bloque;
        });
    }

    /**
     * @param  list<array{numero: int, tipo_comprobante?: string|null, operacion_uuid_cliente?: string|null, usado_en?: string|null}>  $usados
     * @return array{bloque: BloqueFolioDispositivo, resultados: list<array<string, mixed>>}
     */
    public function reportar(User $usuario, Dispositivo $dispositivo, string $bloqueUuid, array $usados, bool $cerrar, ?string $motivo): array
    {
        return DB::transaction(function () use ($usuario, $dispositivo, $bloqueUuid, $usados, $cerrar, $motivo): array {
            $bloque = BloqueFolioDispositivo::query()->where('uuid', $bloqueUuid)->where('dispositivo_id', $dispositivo->id)->lockForUpdate()->first()
                ?? throw new ErrorSincronizacion('bloque_desconocido', 'El bloque no existe o no pertenece a este dispositivo.', 404);

            $resultados = [];
            foreach ($usados as $uso) {
                $resultados[] = ['numero' => (int) $uso['numero']] + $this->registrarUso($bloque, (int) $uso['numero'], $uso['tipo_comprobante'] ?? null, $uso['operacion_uuid_cliente'] ?? null, $uso['usado_en'] ?? null);
            }

            if ($cerrar && $bloque->estado === EstadoBloqueFolio::Activo) {
                $bloque->forceFill([
                    'estado' => EstadoBloqueFolio::Cerrado,
                    'anulados' => $bloque->tamano() - $bloque->usados,
                    'cerrado_en' => CarbonImmutable::now(),
                    'cerrado_por' => $usuario->id,
                    'motivo_cierre' => $motivo !== null ? mb_substr($motivo, 0, 300) : 'conciliación de sincronización',
                ])->save();

                $this->auditoria->registrar('sincronizacion.folios.bloque_cerrado', $bloque, null, [
                    'usados' => $bloque->usados, 'anulados' => $bloque->anulados,
                ]);
            }

            return ['bloque' => $bloque->refresh(), 'resultados' => $resultados];
        });
    }

    /**
     * Uso de folio derivado de una impresión original (numero_reimpresion = 0) en la bitácora.
     */
    public function registrarUsoDesdeImpresion(Dispositivo $dispositivo, string $folio, ?string $tipo, ?string $operacionUuid, ?string $usadoEn): void
    {
        $candidatos = BloqueFolioDispositivo::query()->where('dispositivo_id', $dispositivo->id)->orderByDesc('id')->get();

        foreach ($candidatos as $bloque) {
            if (! str_starts_with($folio, $bloque->prefijo)) {
                continue;
            }

            $resto = substr($folio, strlen($bloque->prefijo));
            if ($resto === '' || ! ctype_digit($resto) || ! $bloque->contiene((int) $resto)) {
                continue;
            }

            $bloqueado = BloqueFolioDispositivo::query()->whereKey($bloque->id)->lockForUpdate()->firstOrFail();
            $this->registrarUso($bloqueado, (int) $resto, $tipo, $operacionUuid, $usadoEn);

            return;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function registrarUso(BloqueFolioDispositivo $bloque, int $numero, ?string $tipo, ?string $operacionUuid, ?string $usadoEn): array
    {
        if (! $bloque->contiene($numero)) {
            return ['estado' => 'fuera_de_rango'];
        }

        $posterior = $bloque->estado === EstadoBloqueFolio::Cerrado;
        $insertado = DB::selectOne(
            'INSERT INTO usos_folio_dispositivo (empresa_id, bloque_id, numero, folio, tipo_comprobante, operacion_uuid_cliente, usado_en, posterior_al_cierre, reportado_en)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (empresa_id, bloque_id, numero) DO NOTHING RETURNING id',
            [$bloque->empresa_id, $bloque->id, $numero, $bloque->folio($numero), $tipo, $operacionUuid, $usadoEn === null ? null : CarbonImmutable::parse($usadoEn), $posterior, CarbonImmutable::now()]
        );

        if ($insertado === null) {
            $previo = DB::table('usos_folio_dispositivo')->where('bloque_id', $bloque->id)->where('numero', $numero)->value('operacion_uuid_cliente');
            $mismo = $operacionUuid === null || $previo === null || strtolower((string) $previo) === strtolower($operacionUuid);

            if (! $mismo) {
                $this->auditoria->registrar('sincronizacion.folios.uso_duplicado', $bloque, null, null, ['numero' => $numero]);
            }

            return ['estado' => $mismo ? 'repetido' : 'conflicto', 'folio' => $bloque->folio($numero)];
        }

        $bloque->forceFill([
            'usados' => $bloque->usados + 1,
            'anulados' => $posterior ? max(0, $bloque->anulados - 1) : $bloque->anulados,
        ])->save();

        return ['estado' => $posterior ? 'registrado_posterior_al_cierre' : 'registrado', 'folio' => $bloque->folio($numero)];
    }
}
