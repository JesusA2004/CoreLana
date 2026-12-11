<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Enums;

/** Nivel de una asignación organizacional. Un nivel superior cubre a los inferiores. */
enum NivelAmbito: string
{
    case Empresa = 'empresa';
    case Region = 'region';
    case Zona = 'zona';
    case Sucursal = 'sucursal';
    case Nodo = 'nodo';
    case Caja = 'caja';

    public function profundidad(): int
    {
        return match ($this) {
            self::Empresa => 0,
            self::Region => 1,
            self::Zona => 2,
            self::Sucursal => 3,
            self::Nodo => 4,
            self::Caja => 5,
        };
    }
}
