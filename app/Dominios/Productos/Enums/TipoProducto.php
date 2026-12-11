<?php

namespace App\Dominios\Productos\Enums;

/**
 * Tipo comercial de producto crediticio.
 *
 * Revolvente existe en el catálogo pero NO está habilitado: requiere línea de crédito,
 * disposiciones y corte/pago mínimo, que el motor aún no implementa.
 */
enum TipoProducto: string
{
    case Individual = 'individual';
    case Grupal = 'grupal';
    case Microcredito = 'microcredito';
    case Comercial = 'comercial';
    case Personal = 'personal';
    case Empresarial = 'empresarial';
    case Revolvente = 'revolvente';

    public function habilitado(): bool
    {
        return $this !== self::Revolvente;
    }

    /**
     * @return list<string>
     */
    public static function valoresHabilitados(): array
    {
        return array_values(array_map(
            fn (self $t) => $t->value,
            array_filter(self::cases(), fn (self $t) => $t->habilitado()),
        ));
    }
}
