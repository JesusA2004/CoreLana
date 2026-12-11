<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Enums;

/**
 * en_cola → procesando → completado → expirado
 *     │           ├→ fallido
 *     │           └→ cancelado (el job atiende la cancelación pedida)
 *     └→ cancelado
 * procesando → en_cola solo al recuperar un trabajo huérfano (latido vencido).
 */
enum EstadoSolicitudReporte: string
{
    case EnCola = 'en_cola';
    case Procesando = 'procesando';
    case Completado = 'completado';
    case Fallido = 'fallido';
    case Cancelado = 'cancelado';
    case Expirado = 'expirado';

    /**
     * @return list<self>
     */
    public function siguientes(): array
    {
        return match ($this) {
            self::EnCola => [self::Procesando, self::Cancelado],
            self::Procesando => [self::Completado, self::Fallido, self::Cancelado, self::EnCola],
            self::Completado => [self::Expirado],
            self::Fallido, self::Cancelado, self::Expirado => [],
        };
    }

    public function puedeIrA(self $destino): bool
    {
        return in_array($destino, $this->siguientes(), true);
    }

    public function esActivo(): bool
    {
        return $this === self::EnCola || $this === self::Procesando;
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $e) => $e->value, self::cases());
    }
}
