<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

enum TipoTasaFondeo: string
{
    case Fija = 'fija';
    case Variable = 'variable';
}
