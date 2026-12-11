<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoCaja: string
{
    case Sucursal = 'sucursal';
    case NodoFijo = 'nodo_fijo';
    case Movil = 'movil';
    case Gestor = 'gestor';
    case Tesoreria = 'tesoreria';
    case Principal = 'principal';
    case Auxiliar = 'auxiliar';
    case Boveda = 'boveda';

    /** Puede custodiar efectivo recibido en entregas (resguardo). */
    public function esCustodia(): bool
    {
        return in_array($this, [self::Boveda, self::Tesoreria, self::Principal], true);
    }
}
