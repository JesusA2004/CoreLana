<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

enum EstadoAsignacionCartera: string
{
    case Activa = 'activa';
    case Liberada = 'liberada';
}
