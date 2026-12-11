<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

enum TipoGeocerca: string
{
    case Circulo = 'circulo';
    case Poligono = 'poligono';
}
