<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Enums;

/**
 * activo → cerrado (los folios no usados quedan anulados; nunca se reutilizan).
 */
enum EstadoBloqueFolio: string
{
    case Activo = 'activo';
    case Cerrado = 'cerrado';
}
