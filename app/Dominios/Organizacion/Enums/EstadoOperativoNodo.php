<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

/**
 * Máquina de estados del nodo operativo.
 *   activo ⇄ suspendido, activo/suspendido → inactivo ⇄ activo, cualquiera → cerrado (terminal).
 */
enum EstadoOperativoNodo: string
{
    case Activo = 'activo';
    case Suspendido = 'suspendido';
    case Inactivo = 'inactivo';
    case Cerrado = 'cerrado';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Activo => [self::Suspendido, self::Inactivo, self::Cerrado],
            self::Suspendido => [self::Activo, self::Inactivo, self::Cerrado],
            self::Inactivo => [self::Activo, self::Cerrado],
            self::Cerrado => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
