<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

enum EstadoCuotaPasivo: string
{
    case Pendiente = 'pendiente';
    case Parcial = 'parcial';
    case Pagada = 'pagada';
}
