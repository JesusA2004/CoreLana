<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

/**
 * vigente → liquidada (cuando el saldo de capital llega a cero; CHECK en PostgreSQL).
 */
enum EstadoDisposicion: string
{
    case Vigente = 'vigente';
    case Liquidada = 'liquidada';
}
