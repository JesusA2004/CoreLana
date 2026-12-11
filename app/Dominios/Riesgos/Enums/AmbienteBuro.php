<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Ambiente del proveedor de buró.
 */
enum AmbienteBuro: string
{
    case Sandbox = 'sandbox';
    case Produccion = 'produccion';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
