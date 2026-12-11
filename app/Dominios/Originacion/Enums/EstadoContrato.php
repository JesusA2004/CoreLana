<?php

namespace App\Dominios\Originacion\Enums;

enum EstadoContrato: string
{
    case Generado = 'generado';
    case Firmado = 'firmado';
    case Cancelado = 'cancelado';
}
