<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Enums;

/**
 * Máquina de estados de operaciones_offline (ADR 0006). Reforzada por el trigger
 * corelana_operacion_offline_transicion().
 *
 *   recibida → recibida (reintento) | aplicada | aplicada_con_observacion | en_revision
 *   en_revision → en_revision | resuelta | recibida (reprocesar)
 */
enum EstadoOperacionOffline: string
{
    case Recibida = 'recibida';
    case Aplicada = 'aplicada';
    case AplicadaConObservacion = 'aplicada_con_observacion';
    case EnRevision = 'en_revision';
    case Resuelta = 'resuelta';

    /**
     * @return list<self>
     */
    public function transicionesPermitidas(): array
    {
        return match ($this) {
            self::Recibida => [self::Recibida, self::Aplicada, self::AplicadaConObservacion, self::EnRevision],
            self::EnRevision => [self::EnRevision, self::Resuelta, self::Recibida],
            default => [],
        };
    }

    public function puedeTransitarA(self $destino): bool
    {
        return in_array($destino, $this->transicionesPermitidas(), true);
    }

    public function esFinal(): bool
    {
        return in_array($this, [self::Aplicada, self::AplicadaConObservacion, self::Resuelta], true);
    }
}
