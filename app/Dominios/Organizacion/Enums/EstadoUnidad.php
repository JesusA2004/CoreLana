<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

/** Estado de región, zona o sucursal. */
enum EstadoUnidad: string
{
    case Activa = 'activa';
    case Inactiva = 'inactiva';
}
