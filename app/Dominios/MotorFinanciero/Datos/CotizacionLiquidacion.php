<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Cotización de liquidación anticipada:
 *   total = capitalVigente + interesDevengado + ivaInteresDevengado + vencidos
 *         + moratorio.interes + moratorio.iva + Σ penalizaciones (monto + IVA)
 */
final readonly class CotizacionLiquidacion
{
    /**
     * @param  list<MontoConcepto>  $penalizaciones
     */
    public function __construct(
        public DateTimeImmutable $fecha,
        public BigDecimal $capitalVigente,
        public BigDecimal $interesDevengado,
        public BigDecimal $ivaInteresDevengado,
        public BigDecimal $vencidos,
        public ResultadoMoratorio $moratorio,
        public array $penalizaciones,
        public BigDecimal $total,
    ) {}
}
