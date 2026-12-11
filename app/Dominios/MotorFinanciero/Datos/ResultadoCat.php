<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

/**
 * Costo Anual Total calculado (ver docs/motor-financiero.md, sección CAT).
 *
 * $tasaPeriodica: TIR por periodo (escala 12).
 * $cat:           (1 + TIR)^periodosPorAño − 1 como fracción (escala 12).
 * $catPorcentaje: CAT en porcentaje con un decimal (forma de presentación de Banxico).
 */
final readonly class ResultadoCat
{
    public function __construct(
        public BigDecimal $tasaPeriodica,
        public BigDecimal $cat,
        public BigDecimal $catPorcentaje,
        public int $iteraciones,
    ) {}
}
