<?php

namespace App\Dominios\Personas\Enums;

enum AlcanceBloqueo: string
{
    case Empresa = 'empresa';
    case Corporativo = 'corporativo';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
