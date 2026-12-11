<?php

namespace App\Dominios\Productos\Enums;

/**
 * Dónde se aplica el redondeo monetario: en cada concepto de la cuota o sobre el total de la cuota.
 */
enum PuntoRedondeo: string
{
    case PorConcepto = 'por_concepto';
    case PorCuota = 'por_cuota';
}
