<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Estado de una visita: planeada → realizada | no_realizada | cancelada. */
enum EstadoVisita: string
{
    case Planeada = 'planeada';
    case Realizada = 'realizada';
    case NoRealizada = 'no_realizada';
    case Cancelada = 'cancelada';

    public function puedeTransitarA(self $destino): bool
    {
        return $this === self::Planeada && $destino !== self::Planeada;
    }
}
