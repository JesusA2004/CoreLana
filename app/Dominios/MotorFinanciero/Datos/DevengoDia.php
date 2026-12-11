<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Devengo de un día (escala 12). $acumulado es el total devengado del periodo hasta ese día.
 */
final readonly class DevengoDia
{
    public function __construct(
        public DateTimeImmutable $fecha,
        public BigDecimal $monto,
        public BigDecimal $acumulado,
    ) {}
}
