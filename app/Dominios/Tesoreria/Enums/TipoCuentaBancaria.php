<?php

namespace App\Dominios\Tesoreria\Enums;

enum TipoCuentaBancaria: string
{
    case Operativa = 'operativa';
    case Concentradora = 'concentradora';
    case Dispersion = 'dispersion';
    case Recaudacion = 'recaudacion';
    case Nomina = 'nomina';
}
