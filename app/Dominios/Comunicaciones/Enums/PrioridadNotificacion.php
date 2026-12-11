<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum PrioridadNotificacion: string
{
    case Baja = 'baja';
    case Normal = 'normal';
    case Alta = 'alta';
}
