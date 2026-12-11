<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Enums;

/**
 * abierto → cerrado | cancelado. A lo más un ciclo abierto por grupo (índice único parcial).
 */
enum EstadoCiclo: string
{
    case Abierto = 'abierto';
    case Cerrado = 'cerrado';
    case Cancelado = 'cancelado';
}
