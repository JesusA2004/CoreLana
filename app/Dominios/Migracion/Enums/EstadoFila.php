<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Enums;

enum EstadoFila: string
{
    case Pendiente = 'pendiente';
    case Valida = 'valida';
    case ConError = 'con_error';
    case Omitida = 'omitida';
    case Aplicada = 'aplicada';
    case Revertida = 'revertida';
}
