<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

/**
 * pendiente_autorizacion → vigente → cumplido | roto; pendiente_autorizacion|vigente → cancelado | escalado
 * (escalado = pasó a reestructura formal del dominio Reestructuras). Reforzado por trigger.
 */
enum EstadoConvenio: string
{
    case PendienteAutorizacion = 'pendiente_autorizacion';
    case Vigente = 'vigente';
    case Cumplido = 'cumplido';
    case Roto = 'roto';
    case Cancelado = 'cancelado';
    case Escalado = 'escalado';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::PendienteAutorizacion => [self::Vigente, self::Cancelado, self::Escalado],
            self::Vigente => [self::Cumplido, self::Roto, self::Cancelado, self::Escalado],
            default => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }
}
