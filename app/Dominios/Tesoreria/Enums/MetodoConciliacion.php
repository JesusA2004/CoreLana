<?php

namespace App\Dominios\Tesoreria\Enums;

enum MetodoConciliacion: string
{
    case Referencia = 'referencia';
    case MontoFecha = 'monto_fecha';
    case Manual = 'manual';
}
