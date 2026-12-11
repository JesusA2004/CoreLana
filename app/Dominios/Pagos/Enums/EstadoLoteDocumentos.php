<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

enum EstadoLoteDocumentos: string
{
    case Pendiente = 'pendiente';
    case Procesando = 'procesando';
    case Terminado = 'terminado';
    case Fallido = 'fallido';
}
