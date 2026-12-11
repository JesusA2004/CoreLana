<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

enum RolAsignacionCartera: string
{
    case Titular = 'titular';
    case VolanteTemporal = 'volante_temporal';
    case Promotor = 'promotor';
    case Coordinador = 'coordinador';
}
