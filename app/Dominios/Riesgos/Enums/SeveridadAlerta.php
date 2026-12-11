<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Severidad de una alerta de riesgo.
 */
enum SeveridadAlerta: string
{
    case Baja = 'baja';
    case Media = 'media';
    case Alta = 'alta';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
