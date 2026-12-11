<?php

namespace App\Dominios\Tesoreria\Enums;

enum OrigenRemesa: string
{
    case Sucursal = 'sucursal';
    case Caja = 'caja';
}
