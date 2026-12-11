<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

/**
 * pendiente → autorizado | revocado; autorizado → revocado | bloqueado; bloqueado → autorizado | revocado.
 * revocado es terminal (un dispositivo revocado debe registrarse de nuevo con autorización).
 */
enum EstadoDispositivo: string
{
    case Pendiente = 'pendiente';
    case Autorizado = 'autorizado';
    case Revocado = 'revocado';
    case Bloqueado = 'bloqueado';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Pendiente => [self::Autorizado, self::Revocado],
            self::Autorizado => [self::Revocado, self::Bloqueado],
            self::Bloqueado => [self::Autorizado, self::Revocado],
            self::Revocado => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
