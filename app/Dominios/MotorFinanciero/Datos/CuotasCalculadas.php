<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

/**
 * Resultado intermedio del cálculo de cuotas sobre una lista de periodos.
 */
final readonly class CuotasCalculadas
{
    /**
     * @param  list<Cuota>  $cuotas
     */
    public function __construct(
        public array $cuotas,
        public ?BigDecimal $cuotaNivelada,
        public ?BigDecimal $capitalPorPeriodo,
    ) {}
}
