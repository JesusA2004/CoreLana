<?php

namespace App\Dominios\Personas\Enums;

enum OrigenColaborador: string
{
    case Manual = 'manual';
    case People = 'people';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
