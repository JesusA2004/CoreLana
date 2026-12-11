<?php

namespace App\Dominios\Personas\Enums;

enum TipoBloqueo: string
{
    case Impago = 'impago';
    case Castigo = 'castigo';
    case Fraude = 'fraude';
    case Pld = 'pld';
    case DecisionComite = 'decision_comite';
    case Otro = 'otro';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
