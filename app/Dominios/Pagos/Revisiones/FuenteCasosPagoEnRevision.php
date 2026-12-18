<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Revisiones;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Servicios\ServicioRevisiones;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bandeja de revisiones — pagos en_revision (crédito no identificado, error de aplicación, etc.).
 *
 * Acción `aplicar` (opcionalmente con credito_uuid si el pago no tiene crédito) = ServicioPagos::aplicarEnRevision
 * con el permiso pagos.pago.aplicar_revision (por monto) en el ámbito del pago, exactamente como el endpoint
 * POST /pagos/{uuid}/aplicar. Si el pago venía de una operación offline que también quedó en revisión, esa
 * operación se reprocesa (Sincronización, mismo origen ⇒ mismo pago) para que el dispositivo vea el resultado.
 */
final class FuenteCasosPagoEnRevision implements FuenteCasosRevision
{
    public const TIPO = 'pagos.pago_en_revision';

    public function __construct(
        private readonly ServicioPagos $pagos,
        private readonly Autorizador $autorizador,
        private readonly ServicioRevisiones $revisionesSincronizacion,
    ) {}

    public function tipo(): string
    {
        return self::TIPO;
    }

    public function descripcion(): string
    {
        return 'Pagos recibidos que no se pudieron aplicar (crédito no identificado, error de aplicación)';
    }

    public function slaHorasPorOmision(): int
    {
        return 4;
    }

    public function eventos(): array
    {
        return ['pagos.pago_en_revision', 'pagos.pago_aplicado'];
    }

    public function fuenteDesdeEvento(EventoOutbox $evento): ?string
    {
        $uuid = $evento->carga['pago_uuid'] ?? null;

        return is_string($uuid) ? $uuid : null;
    }

    public function pendientes(FiltroCasosFuente $filtro): iterable
    {
        $consulta = Pago::query()->where('estado', EstadoPago::EnRevision->value);
        $filtro->aplicar($consulta, 'sucursal_id', 'ruta_id', 'registrado_en', 'monto');

        foreach ($consulta->lazyById(500, 'id') as $pago) {
            yield $this->foto($pago);
        }
    }

    public function caso(string $fuenteUuid): ?CasoFuente
    {
        $pago = Pago::query()->where('uuid', $fuenteUuid)->first();

        return $pago === null ? null : $this->foto($pago);
    }

    public function detalle(string $fuenteUuid): array
    {
        $pago = Pago::query()->where('uuid', $fuenteUuid)->first();
        if ($pago === null) {
            return [];
        }
        $credito = $pago->credito_id === null ? null : Credito::query()->find($pago->credito_id, ['uuid', 'numero_contrato']);

        return [
            'pago_uuid' => $pago->uuid,
            'folio' => $pago->folio,
            'estado' => $pago->estado->value,
            'canal' => $pago->canal->value,
            'monto' => (string) $pago->monto,
            'fecha_valor' => $pago->fecha_valor->toDateString(),
            'registrado_en' => $pago->registrado_en->toIso8601String(),
            'capturado_en' => $pago->capturado_en?->toIso8601String(),
            'credito_uuid' => $credito?->uuid,
            'numero_contrato' => $credito->numero_contrato ?? null,
            'numero_contrato_capturado' => $pago->numero_contrato_capturado,
            'referencia' => $pago->referencia,
            'operacion_offline_uuid' => $pago->origen_offline_uuid,
            'observaciones' => $pago->observaciones,
            'enlaces' => ['pago' => '/api/v1/pagos/'.$pago->uuid, 'credito' => $credito === null ? null : '/api/v1/creditos/'.$credito->uuid],
        ];
    }

    public function acciones(CasoFuente $caso): array
    {
        $sinCredito = ($caso->referencias['credito_uuid'] ?? null) === null;

        return [new AccionCaso(
            'aplicar',
            $sinCredito ? 'Asignar el crédito correcto y aplicar el pago' : 'Reintentar la aplicación del pago',
            ['credito_uuid' => $sinCredito ? ['required', 'uuid'] : ['nullable', 'uuid']],
            true,
            Permisos::PAGO_APLICAR_REVISION,
        )];
    }

    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion
    {
        /** @var Pago $pago */
        $pago = Pago::query()->where('uuid', $caso->fuenteUuid)->firstOrFail();
        $this->autorizador->verificar($usuario, Permisos::PAGO_APLICAR_REVISION, $pago->ambito(), $pago->monto);

        $r = $this->pagos->aplicarEnRevision($pago->uuid, $usuario, isset($datos['credito_uuid']) ? (string) $datos['credito_uuid'] : null);

        if ($r->pago->estado->estaAplicado() && $r->pago->origen_offline_uuid !== null) {
            /** @var OperacionOffline|null $op */
            $op = OperacionOffline::query()->where('uuid', $r->pago->origen_offline_uuid)->where('estado', EstadoOperacionOffline::EnRevision->value)->first();
            if ($op !== null) {
                $this->revisionesSincronizacion->resolver($op, $usuario, 'reprocesar', 'Pago '.$r->pago->folio.' resuelto desde la bandeja de revisiones.');
            }
        }

        return new ResultadoResolucion($r->estado, $r->observaciones, $r->referencias());
    }

    /** Pago sin crédito identificado: la sucursal de la caja o de la operación offline que lo trajo (para el supervisor). */
    private static function sucursalOperativa(Pago $pago): ?int
    {
        $id = $pago->caja_id !== null ? DB::table('cajas')->where('id', $pago->caja_id)->value('sucursal_id') : null;
        if ($id === null && $pago->origen_offline_uuid !== null) {
            $id = DB::table('operaciones_offline')->where('empresa_id', $pago->empresa_id)->where('uuid', $pago->origen_offline_uuid)->value('sucursal_id');
        }

        return $id === null ? null : (int) $id;
    }

    private function foto(Pago $pago): CasoFuente
    {
        $motivo = 'en_revision';
        $observaciones = $pago->observaciones;
        if ($observaciones !== []) {
            $motivo = (string) ($observaciones[array_key_last($observaciones)]['codigo'] ?? 'en_revision');
        }
        $creditoUuid = $pago->credito_id === null ? null : (string) DB::table('creditos')->where('id', $pago->credito_id)->value('uuid');

        return new CasoFuente(
            tipo: self::TIPO,
            fuenteUuid: $pago->uuid,
            pendiente: $pago->estado === EstadoPago::EnRevision,
            sucursalId: $pago->sucursal_id ?? self::sucursalOperativa($pago),
            rutaId: $pago->ruta_id,
            monto: $pago->monto,
            generadoPor: $pago->operado_por,
            ocurridoEn: CarbonImmutable::instance($pago->registrado_en),
            motivo: $motivo,
            resumen: 'Pago '.$pago->folio.' por '.$pago->monto.' ('.$pago->canal->value.') en revisión: '.$motivo,
            prioridad: $pago->canal->value === 'campo' ? 1 : 2,
            referencias: array_filter([
                'pago_folio' => $pago->folio,
                'credito_uuid' => $creditoUuid,
                'operacion_offline_uuid' => $pago->origen_offline_uuid,
            ], fn ($v) => $v !== null && $v !== ''),
        );
    }
}
