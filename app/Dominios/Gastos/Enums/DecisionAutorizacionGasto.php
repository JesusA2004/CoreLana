<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

enum DecisionAutorizacionGasto: string
{
    case Aprobado = 'aprobado';
    case Rechazado = 'rechazado';
}
