<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Cómo se cobra un concepto que se causa al desembolso.
 */
enum TratamientoCargoInicial: string
{
    /** Se descuenta del monto entregado: desembolso neto = monto − cargo − IVA. */
    case DescontadoDelDesembolso = 'descontado';

    /** Se suma al principal financiado: principal = monto + cargo + IVA; genera interés. */
    case Financiado = 'financiado';
}
