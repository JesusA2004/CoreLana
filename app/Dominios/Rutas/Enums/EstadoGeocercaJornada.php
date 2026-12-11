<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/**
 * Máquina de estado de geocerca por jornada.
 *
 * desconocido → dentro | fuera (fuera solo tras N puntos consecutivos o M minutos sostenidos)
 * dentro → fuera (abre alerta fuera_de_ruta) ; fuera → dentro (cierra la alerta)
 * sin_area: la ruta no tiene área permitida; no se evalúa.
 */
enum EstadoGeocercaJornada: string
{
    case Desconocido = 'desconocido';
    case Dentro = 'dentro';
    case Fuera = 'fuera';
    case SinArea = 'sin_area';

    public function puedeTransitarA(self $destino): bool
    {
        return match ($this) {
            self::Desconocido => in_array($destino, [self::Dentro, self::Fuera, self::SinArea], true),
            self::Dentro => in_array($destino, [self::Fuera, self::SinArea], true),
            self::Fuera => in_array($destino, [self::Dentro, self::SinArea], true),
            self::SinArea => in_array($destino, [self::Desconocido, self::Dentro, self::Fuera], true),
        };
    }
}
