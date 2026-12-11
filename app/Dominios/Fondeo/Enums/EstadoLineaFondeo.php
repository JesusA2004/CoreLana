<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Enums;

/**
 * activa ⇄ suspendida → cancelada (terminal). Solo una línea activa y vigente admite disposiciones.
 */
enum EstadoLineaFondeo: string
{
    case Activa = 'activa';
    case Suspendida = 'suspendida';
    case Cancelada = 'cancelada';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Activa => [self::Suspendida, self::Cancelada],
            self::Suspendida => [self::Activa, self::Cancelada],
            self::Cancelada => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
