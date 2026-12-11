<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Devengo de interés de un periodo hasta una fecha de corte. Σ diario.monto = acumulado (exacto).
 */
final readonly class DevengoPeriodo
{
    /**
     * @param  list<DevengoDia>  $diario
     */
    public function __construct(
        public DateTimeImmutable $fechaInicio,
        public DateTimeImmutable $fechaCorte,
        public int $dias,
        public BigDecimal $acumulado,
        public array $diario,
    ) {}
}
