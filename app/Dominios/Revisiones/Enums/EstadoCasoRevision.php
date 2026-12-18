<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Enums;

/**
 * Máquina de estados del caso de revisión (reforzada por CHECK y trigger en casos_revision):
 *
 *   abierto → asignado | resuelto | descartado
 *   asignado → asignado (reasignar) | resuelto | descartado
 *   resuelto → abierto (solo si el ORIGEN vuelve a quedar pendiente: reapertura automática)
 *   descartado: final
 */
enum EstadoCasoRevision: string
{
    case Abierto = 'abierto';
    case Asignado = 'asignado';
    case Resuelto = 'resuelto';
    case Descartado = 'descartado';

    /** @return list<self> */
    public function siguientes(): array
    {
        return match ($this) {
            self::Abierto => [self::Asignado, self::Resuelto, self::Descartado],
            self::Asignado => [self::Asignado, self::Resuelto, self::Descartado],
            self::Resuelto => [self::Abierto],
            self::Descartado => [],
        };
    }

    public function puedeIrA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function vigente(): bool
    {
        return $this === self::Abierto || $this === self::Asignado;
    }

    /** @return list<string> */
    public static function vigentes(): array
    {
        return [self::Abierto->value, self::Asignado->value];
    }
}
