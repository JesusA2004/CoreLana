<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

/**
 * activa ⇄ suspendida → cerrada (terminal). Solo una fuente activa recibe asignaciones y disposiciones.
 */
enum EstadoFuenteFondeo: string
{
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Cerrada = 'cerrada';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Activa => [self::Suspendida, self::Cerrada],
            self::Suspendida => [self::Activa, self::Cerrada],
            self::Cerrada => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
