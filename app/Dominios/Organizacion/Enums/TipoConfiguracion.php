<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

enum TipoConfiguracion: string
{
    case Texto = 'texto';
    case Entero = 'entero';
    case Decimal = 'decimal';
    case Booleano = 'booleano';
    case Lista = 'lista';
    case Objeto = 'objeto';
}
