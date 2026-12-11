<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum Periodicidad: string
{
    case Diaria = 'diaria';
    case Semanal = 'semanal';
    case Mensual = 'mensual';
}
