<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Enums;

enum DecisionAprobacion: string
{
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
}
