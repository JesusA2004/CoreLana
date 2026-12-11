<?php

namespace App\Dominios\Personas\Enums;

enum OperacionBloqueo: string
{
    case Originacion = 'originacion';
    case Renovacion = 'renovacion';
    case Desembolso = 'desembolso';
    case Reestructura = 'reestructura';
    case RegistroApp = 'registro_app';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
