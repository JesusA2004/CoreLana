<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Base sobre la que se calcula el interés moratorio de una cuota vencida.
 */
enum BaseMoratorio: string
{
    /** Solo el capital vencido no pagado. */
    case CapitalVencido = 'capital_vencido';

    /**
     * Capital + interés ordinario + cargos/comisiones/seguros vencidos no pagados.
     * Excluye IVA y moratorios (no se cobra moratorio sobre IVA ni sobre moratorio).
     */
    case CuotaVencida = 'cuota_vencida';
}
