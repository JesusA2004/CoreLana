<?php

namespace App\Dominios\Personas\Enums;

enum EstadoPersona: string
{
    case Activa = 'activa';
    case Inactiva = 'inactiva';
    case Fusionada = 'fusionada';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
