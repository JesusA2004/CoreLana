<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;

/**
 * Concepto causado al desembolso, con su tratamiento (descontado o financiado).
 */
final readonly class CargoInicialCalculado
{
    public function __construct(
        public MontoConcepto $concepto,
        public TratamientoCargoInicial $tratamiento,
    ) {}
}
