<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Contratos;

use App\Dominios\Reestructuras\Datos\LiquidacionCreditosAnteriores;
use App\Dominios\Reestructuras\Servicios\ServicioLiquidacionesRenovacion;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto público de Reestructuras para Desembolsos (liquidación de créditos anteriores en renovación,
 * refinanciamiento y unificación). Reestructuras produce las condiciones autorizadas y la cotización;
 * Desembolsos ejecuta el descuento `liquidacion_credito` y, al aplicarlo, informa con
 * registrarLiquidacion() (o Reestructuras lo detecta por el outbox creditos.pago_aplicado_credito
 * con clase DESCUENTO).
 */
#[Bind(ServicioLiquidacionesRenovacion::class)]
interface ConsultaLiquidacionesRenovacion
{
    /** Cotización viva a la fecha de los créditos de una solicitud (autorizada o aplicada). */
    public function cotizacionesParaRenovacion(string $solicitudReestructuraUuid, CarbonImmutable|string|null $fecha = null): LiquidacionCreditosAnteriores;

    /** Liquidaciones pendientes del crédito nuevo (null si el crédito no proviene de una renovación aplicada). */
    public function paraCreditoNuevo(string $creditoNuevoUuid, CarbonImmutable|string|null $fecha = null): ?LiquidacionCreditosAnteriores;

    /** Desembolsos informa la liquidación aplicada (idempotente; una sola vez por relación). */
    public function registrarLiquidacion(string $creditoAnteriorUuid, string $creditoNuevoUuid, string $monto, string $movimientoUuid): void;
}
