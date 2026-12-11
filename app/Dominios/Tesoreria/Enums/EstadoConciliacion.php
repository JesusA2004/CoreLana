<?php

namespace App\Dominios\Tesoreria\Enums;

enum EstadoConciliacion: string
{
    case Conciliado = 'conciliado';
    case Deshecha = 'deshecha';
    case Excepcion = 'excepcion';
    case Resuelta = 'resuelta';
}
