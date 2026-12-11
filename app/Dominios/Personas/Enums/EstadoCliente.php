<?php

namespace App\Dominios\Personas\Enums;

/**
 * Máquina de estados del rol cliente.
 */
enum EstadoCliente: string
{
    case Prospecto = 'prospecto';
    case Activo = 'activo';
    case Inactivo = 'inactivo';
    case Bloqueado = 'bloqueado';
    case Baja = 'baja';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Prospecto => [self::Activo, self::Bloqueado, self::Baja],
            self::Activo => [self::Inactivo, self::Bloqueado, self::Baja],
            self::Inactivo => [self::Activo, self::Bloqueado, self::Baja],
            self::Bloqueado => [self::Activo, self::Inactivo, self::Baja],
            self::Baja => [],
        };
    }

    public function puedeTransitarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
