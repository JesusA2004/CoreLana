<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Enums;

/**
 * Máquina de estados de la solicitud de desembolso (reforzada por el trigger solicitudes_desembolso_validar):
 *
 *   pendiente → autorizada → en_proceso → ejecutada
 *                                     └→ fallida → reintentada → en_proceso …
 *   autorizada | fallida | reintentada → pendiente (recotización de la liquidación: nueva ronda de autorización)
 *   pendiente | autorizada | en_proceso (sin envío vivo) | fallida | reintentada → cancelada
 *
 * en_proceso puede quedar con observaciones (p. ej. efectivo insuficiente en la caja): el registro nunca se pierde.
 */
enum EstadoSolicitudDesembolso: string
{
    case Pendiente = 'pendiente';
    case Autorizada = 'autorizada';
    case EnProceso = 'en_proceso';
    case Ejecutada = 'ejecutada';
    case Fallida = 'fallida';
    case Reintentada = 'reintentada';
    case Cancelada = 'cancelada';

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Pendiente => [self::Autorizada, self::Cancelada],
            self::Autorizada => [self::EnProceso, self::Cancelada, self::Pendiente],
            self::EnProceso => [self::Ejecutada, self::Fallida, self::Cancelada],
            self::Fallida => [self::Reintentada, self::Cancelada, self::Pendiente],
            self::Reintentada => [self::EnProceso, self::Cancelada, self::Pendiente],
            self::Ejecutada, self::Cancelada => [],
        };
    }

    public function puedeIrA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function esFinal(): bool
    {
        return $this->siguientes() === [];
    }

    /** Estados desde los que se puede ejecutar (entregar / dispersar). */
    public function ejecutable(): bool
    {
        return in_array($this, [self::Autorizada, self::EnProceso, self::Reintentada], true);
    }
}
