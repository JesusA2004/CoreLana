<?php

namespace App\Dominios\Personas\Enums;

enum EstadoColaborador: string
{
    case Activo = 'activo';
    case Suspendido = 'suspendido';
    case Baja = 'baja';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
