<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

/**
 * Clasificación de un cobro para la efectividad (Lendus V12.9.4; mismos valores que Pagos\TramoCobranza):
 *  S sano, A atraso, V vencido.
 */
enum TramoCobro: string
{
    case Sano = 'S';
    case Atraso = 'A';
    case Vencido = 'V';
}
