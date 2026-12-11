<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Estado de una jornada de campo: abierta → cerrada (sin reapertura). */
enum EstadoJornada: string
{
    case Abierta = 'abierta';
    case Cerrada = 'cerrada';

    public function puedeTransitarA(self $destino): bool
    {
        return $this === self::Abierta && $destino === self::Cerrada;
    }
}
