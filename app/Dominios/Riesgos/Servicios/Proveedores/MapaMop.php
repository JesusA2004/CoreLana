<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

/**
 * Manera de pago (MOP) → días de atraso máximos que representa (escala estándar de las SIC).
 */
final class MapaMop
{
    public static function diasAtraso(string $mop): int
    {
        return match ($mop) {
            '00', '01' => 0,
            '02' => 29,
            '03' => 59,
            '04' => 89,
            '05' => 119,
            '06' => 149,
            default => (int) $mop >= 7 ? 365 : 0,
        };
    }
}
