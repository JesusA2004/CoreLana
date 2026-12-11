<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

/**
 * enviada (efectivo en tránsito) ──► recibida | rechazada (se devuelve a la caja origen).
 */
enum EstadoTransferenciaCaja: string
{
    case Enviada = 'enviada';
    case Recibida = 'recibida';
    case Rechazada = 'rechazada';
}
