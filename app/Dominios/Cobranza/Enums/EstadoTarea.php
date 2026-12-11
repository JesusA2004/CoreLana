<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

enum EstadoTarea: string
{
    case Vigente = 'vigente';
    case Revocada = 'revocada';
    case Vencida = 'vencida';
}
