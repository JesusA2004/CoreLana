<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum OrigenDiferencia: string
{
    case Apertura = 'apertura';
    case Arqueo = 'arqueo';
    case Cierre = 'cierre';
    case Entrega = 'entrega';
}
