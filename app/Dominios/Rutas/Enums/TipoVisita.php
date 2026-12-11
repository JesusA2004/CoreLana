<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Propósito de la visita de campo. */
enum TipoVisita: string
{
    case Cobranza = 'cobranza';
    case Verificacion = 'verificacion';
    case Promocion = 'promocion';
    case Seguimiento = 'seguimiento';
    case Entrega = 'entrega';
    case Otro = 'otro';
}
