<?php

namespace App\Dominios\Tesoreria\Enums;

enum DestinoFondeo: string
{
    case Sucursal = 'sucursal';
    case Caja = 'caja';
    case CuentaBancaria = 'cuenta_bancaria';
}
