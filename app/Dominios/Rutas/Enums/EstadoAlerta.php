<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Estado de una alerta (abierta → cerrada | descartada). */
enum EstadoAlerta: string
{
    case Abierta = 'abierta';
    case Cerrada = 'cerrada';
    case Descartada = 'descartada';
}
