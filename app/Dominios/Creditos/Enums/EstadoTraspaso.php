<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * borrador → validado → autorizado → ejecutando → ejecutado | fallido;
 * borrador/validado/autorizado/fallido → cancelado; fallido → ejecutando (reintento idempotente).
 */
enum EstadoTraspaso: string
{
    case Borrador = 'borrador';
    case Validado = 'validado';
    case Autorizado = 'autorizado';
    case Ejecutando = 'ejecutando';
    case Ejecutado = 'ejecutado';
    case Fallido = 'fallido';
    case Cancelado = 'cancelado';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::Borrador => [self::Validado, self::Cancelado],
            self::Validado => [self::Validado, self::Autorizado, self::Cancelado],
            self::Autorizado => [self::Ejecutando, self::Cancelado],
            self::Ejecutando => [self::Ejecutado, self::Fallido],
            self::Fallido => [self::Ejecutando, self::Cancelado],
            default => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }
}
