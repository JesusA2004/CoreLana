<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Enums;

/**
 * pendiente → aprobada | rechazada | expirada | cancelada;  aprobada → ejecutada | expirada.
 */
enum EstadoSolicitudAutorizacion: string
{
    case Pendiente = 'pendiente';
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
    case Expirada = 'expirada';
    case Cancelada = 'cancelada';
    case Ejecutada = 'ejecutada';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Pendiente => [self::Aprobada, self::Rechazada, self::Expirada, self::Cancelada],
            self::Aprobada => [self::Ejecutada, self::Expirada],
            default => [],
        };
    }

    public function puedeCambiarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }
}
