<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum EstadoEnvio: string
{
    case Pendiente = 'pendiente';
    case Enviado = 'enviado';
    case Fallido = 'fallido';
    case Descartado = 'descartado';
}
