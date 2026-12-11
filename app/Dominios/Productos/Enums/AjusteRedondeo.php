<?php

namespace App\Dominios\Productos\Enums;

/**
 * Dónde se absorbe la diferencia acumulada de redondeo.
 */
enum AjusteRedondeo: string
{
    case UltimaCuota = 'ultima_cuota';
}
