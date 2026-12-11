<?php

namespace App\Dominios\Productos\Enums;

/**
 * Base de cálculo de un cargo o seguro. monto_fijo/por_cuota usan columna monto; porcentaje_* usan columna tasa (fracción).
 */
enum TipoCalculoConcepto: string
{
    case MontoFijo = 'monto_fijo';
    case PorcentajeMonto = 'porcentaje_monto';
    case PorcentajeSaldo = 'porcentaje_saldo';
    case PorCuota = 'por_cuota';
}
