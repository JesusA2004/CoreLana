<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

/**
 * Resultado del simulador. $cat es null si no se pidió o si no es calculable con la
 * metodología implementada (ver $notaCat).
 */
final readonly class ResultadoSimulacion
{
    public function __construct(
        public ParametrosTabla $parametros,
        public TablaAmortizacion $tabla,
        public BigDecimal $tasaAnualAplicada,
        public ?ReglaTasa $reglaAplicada,
        public ?ResultadoCat $cat,
        public string $notaCat,
    ) {}
}
