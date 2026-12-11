<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoCorte: string
{
    case Parcial = 'parcial';
    case Final = 'final';
}
