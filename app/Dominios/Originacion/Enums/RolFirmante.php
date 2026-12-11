<?php

namespace App\Dominios\Originacion\Enums;

enum RolFirmante: string
{
    case Titular = 'titular';
    case Aval = 'aval';
    case Representante = 'representante';
    case Empresa = 'empresa';
}
