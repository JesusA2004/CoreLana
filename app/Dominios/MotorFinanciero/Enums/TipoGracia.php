<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Tipo de periodo de gracia al inicio del crédito.
 */
enum TipoGracia: string
{
    /** Gracia de capital: no se amortiza capital, el interés del periodo sí se paga. */
    case Capital = 'capital';

    /** Gracia de capital e interés: no se paga nada; el interés se capitaliza o se difiere. */
    case CapitalEInteres = 'capital_e_interes';
}
