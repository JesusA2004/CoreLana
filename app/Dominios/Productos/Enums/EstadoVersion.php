<?php

namespace App\Dominios\Productos\Enums;

/**
 * Estado de una versión de producto. Publicada y retirada son inmutables (trigger productos_proteger_version).
 */
enum EstadoVersion: string
{
    case Borrador = 'borrador';
    case Publicada = 'publicada';
    case Retirada = 'retirada';
}
