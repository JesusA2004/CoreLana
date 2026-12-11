<?php

namespace App\Dominios\Personas\Enums;

enum TipoPersona: string
{
    case Fisica = 'fisica';
    case Moral = 'moral';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
