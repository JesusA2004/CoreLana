<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum EstadoCaja: string
{
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Inactiva = 'inactiva';
}
