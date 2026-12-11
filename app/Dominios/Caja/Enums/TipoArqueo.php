<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Enums;

enum TipoArqueo: string
{
    case Apertura = 'apertura';
    case Parcial = 'parcial';
    case CorteParcial = 'corte_parcial';
    case Cierre = 'cierre';
    case RecepcionEntrega = 'recepcion_entrega';
}
