<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

/** solicitado → ejecutado (autorizado por otra persona) | rechazado. */
enum EstadoReversoPago: string
{
    case Solicitado = 'solicitado';
    case Ejecutado = 'ejecutado';
    case Rechazado = 'rechazado';
}
