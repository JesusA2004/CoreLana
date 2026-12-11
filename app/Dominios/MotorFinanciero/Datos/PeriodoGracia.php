<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;

/**
 * Gracia en las primeras $periodos cuotas (cuentan dentro del plazo total).
 */
final readonly class PeriodoGracia
{
    public function __construct(
        public int $periodos,
        public TipoGracia $tipo = TipoGracia::Capital,
        public TratamientoInteresGracia $tratamientoInteres = TratamientoInteresGracia::Capitalizar,
    ) {
        if ($periodos < 0) {
            throw new ExcepcionMotorFinanciero('Los periodos de gracia no pueden ser negativos.');
        }
    }
}
