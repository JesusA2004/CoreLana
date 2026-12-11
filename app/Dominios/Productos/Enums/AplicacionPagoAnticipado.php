<?php

namespace App\Dominios\Productos\Enums;

/**
 * Cómo se aplica un pago anticipado a capital.
 */
enum AplicacionPagoAnticipado: string
{
    case ReduccionPlazo = 'reduccion_plazo';
    case ReduccionCuota = 'reduccion_cuota';
    case Elegible = 'elegible';
}
