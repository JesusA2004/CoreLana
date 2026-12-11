<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Escuchas;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Dominios\Reestructuras\Servicios\ServicioLiquidacionesRenovacion;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Illuminate\Support\Facades\DB;

/**
 * creditos.pago_aplicado_credito con clase DESCUENTO (liquidación del crédito anterior desde el desembolso
 * del crédito nuevo) → completa monto_liquidado de la relación pendiente de ese crédito origen.
 * Solo actúa si hay UNA relación pendiente (si no, Desembolsos debe llamar registrarLiquidacion()).
 */
final class RegistrarLiquidacionCreditoAnterior
{
    public function __construct(private readonly ServicioLiquidacionesRenovacion $liquidaciones) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'creditos.pago_aplicado_credito' || $evento->empresaId === null || ($evento->carga['clase_transaccion'] ?? null) !== 'DESCUENTO') {
            return;
        }
        $credito = $evento->carga['credito_uuid'] ?? null;
        $movimiento = $evento->carga['movimiento_uuid'] ?? null;
        $monto = $evento->carga['aplicado'] ?? $evento->carga['monto'] ?? null;
        if (! is_string($credito) || ! is_string($movimiento) || ! is_string($monto)) {
            return;
        }
        ProcesadorIdempotente::unaVez('reestructuras.liquidacion_credito_anterior', $evento->uuid, function () use ($credito, $movimiento, $monto): void {
            DB::transaction(function () use ($credito, $movimiento, $monto): void {
                $origen = Credito::query()->where('uuid', $credito)->value('id');
                $pendientes = RelacionCredito::query()->where('credito_origen_id', $origen)->where('tipo', '<>', 'reestructura')
                    ->whereNull('liquidado_en')->lockForUpdate()->get();
                if ($pendientes->count() === 1 && $monto !== '0.00') {
                    $this->liquidaciones->marcar($pendientes->first(), $monto, $movimiento);
                }
            });
        });
    }
}
