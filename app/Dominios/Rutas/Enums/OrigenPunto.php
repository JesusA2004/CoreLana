<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Fuente de la ubicación reportada por el dispositivo. */
enum OrigenPunto: string
{
    case Gps = 'gps';
    case Red = 'red';
    case Manual = 'manual';
}
