<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Base sobre la que se calcula un concepto configurado (cargo, comisión, seguro).
 * Los porcentajes son fracciones por evento: 0.01 = 1 % por cuota (si es periódico)
 * o 1 % una sola vez (si es al desembolso). No son tasas anuales.
 */
enum BaseCalculoConcepto: string
{
    /** El valor es un monto fijo en moneda. */
    case MontoFijo = 'monto_fijo';

    /** Porcentaje sobre el monto solicitado (original). */
    case PorcentajeMonto = 'porcentaje_monto';

    /** Porcentaje sobre el saldo insoluto al inicio del periodo de la cuota. */
    case PorcentajeSaldoInsoluto = 'porcentaje_saldo_insoluto';
}
