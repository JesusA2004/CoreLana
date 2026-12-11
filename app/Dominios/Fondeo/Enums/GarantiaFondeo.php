<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

enum GarantiaFondeo: string
{
    case Ninguna = 'ninguna';
    case CarteraCedida = 'cartera_cedida';
    case Liquida = 'liquida';
    case Prendaria = 'prendaria';
    case Hipotecaria = 'hipotecaria';
    case Mixta = 'mixta';
}
