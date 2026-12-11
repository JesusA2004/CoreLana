<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Moratorio de una cuota en el rango (fechaInicio, fechaFin]: días = fechaFin − fechaInicio.
 */
final readonly class MoratorioCuota
{
    public function __construct(
        public int $numeroCuota,
        public BigDecimal $base,
        public DateTimeImmutable $fechaInicio,
        public DateTimeImmutable $fechaFin,
        public int $dias,
        public BigDecimal $interes,
        public BigDecimal $iva,
    ) {}
}
