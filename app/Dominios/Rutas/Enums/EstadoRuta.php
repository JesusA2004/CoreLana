<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Estado de una ruta de campo. */
enum EstadoRuta: string
{
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Inactiva = 'inactiva';
}
