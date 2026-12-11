<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/**
 * borrador → validado → ejecutando → ejecutado | fallido ; borrador|validado → cancelado.
 * validado → borrador al editar o al revalidar con errores; fallido → borrador al revalidar.
 */
enum EstadoPlanRotacion: string
{
    case Borrador = 'borrador';
    case Validado = 'validado';
    case Ejecutando = 'ejecutando';
    case Ejecutado = 'ejecutado';
    case Fallido = 'fallido';
    case Cancelado = 'cancelado';

    public function puedeTransitarA(self $destino): bool
    {
        return match ($this) {
            self::Borrador => in_array($destino, [self::Validado, self::Cancelado], true),
            self::Validado => in_array($destino, [self::Borrador, self::Validado, self::Ejecutando, self::Cancelado], true),
            self::Ejecutando => in_array($destino, [self::Ejecutado, self::Fallido], true),
            self::Fallido => in_array($destino, [self::Borrador, self::Validado], true),
            default => false,
        };
    }
}
