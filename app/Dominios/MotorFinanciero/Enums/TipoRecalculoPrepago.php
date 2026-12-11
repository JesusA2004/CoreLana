<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Recalculo del calendario tras un abono anticipado a capital.
 */
enum TipoRecalculoPrepago: string
{
    /** Se conserva la cuota (o el capital por periodo) y se eliminan cuotas finales. */
    case ReduccionPlazo = 'reduccion_plazo';

    /** Se conservan las fechas restantes y se recalcula una cuota menor. */
    case ReduccionCuota = 'reduccion_cuota';
}
