<?php

namespace App\Dominios\Tesoreria\Enums;

enum EstadoCuentaBancaria: string
{
    case Activa = 'activa';
    case Inactiva = 'inactiva';
}
