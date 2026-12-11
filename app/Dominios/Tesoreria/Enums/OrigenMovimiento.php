<?php

namespace App\Dominios\Tesoreria\Enums;

enum OrigenMovimiento: string
{
    case EstadoCuenta = 'estado_cuenta';
    case Manual = 'manual';
    case Sistema = 'sistema';
}
