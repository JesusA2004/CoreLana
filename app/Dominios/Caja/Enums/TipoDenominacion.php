<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoDenominacion: string
{
    case Billete = 'billete';
    case Moneda = 'moneda';
}
