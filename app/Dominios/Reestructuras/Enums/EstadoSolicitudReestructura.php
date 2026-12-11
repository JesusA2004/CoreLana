<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Enums;

/**
 * Máquina de estados de la solicitud de reestructura (historial inmutable):
 *
 *   borrador ─► simulada ─► en_autorizacion ─► autorizada ─► aplicada
 *      │           │  ▲            │              │
 *      │           └──┘ (re-simular)└─► rechazada └─► cancelada
 *      └──────────┴───────────────────► cancelada
 *
 * Finales: rechazada, aplicada, cancelada (un trigger impide modificarlas).
 */
enum EstadoSolicitudReestructura: string
{
    case Borrador = 'borrador';
    case Simulada = 'simulada';
    case EnAutorizacion = 'en_autorizacion';
    case Autorizada = 'autorizada';
    case Rechazada = 'rechazada';
    case Aplicada = 'aplicada';
    case Cancelada = 'cancelada';

    /** @return list<self> */
    public function transiciones(): array
    {
        return match ($this) {
            self::Borrador => [self::Simulada, self::Cancelada],
            self::Simulada => [self::Simulada, self::EnAutorizacion, self::Cancelada],
            self::EnAutorizacion => [self::Autorizada, self::Rechazada, self::Cancelada],
            self::Autorizada => [self::Aplicada, self::Cancelada],
            default => [],
        };
    }

    public function puedePasarA(self $destino): bool
    {
        return in_array($destino, $this->transiciones(), true);
    }

    public function esFinal(): bool
    {
        return $this->transiciones() === [];
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $e) => $e->value, self::cases());
    }
}
