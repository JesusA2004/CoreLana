<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

/**
 * pendiente → cumplida (pagado ≥ monto dentro de la ventana) | parcial (0 < pagado < monto al vencer la
 * tolerancia) | incumplida (nada pagado al vencer la tolerancia) | cancelada (manual o reemplazada).
 * Los estados finales no cambian (trigger cobranza_proteger_promesa).
 */
enum EstadoPromesa: string
{
    case Pendiente = 'pendiente';
    case Cumplida = 'cumplida';
    case Parcial = 'parcial';
    case Incumplida = 'incumplida';
    case Cancelada = 'cancelada';

    public function esFinal(): bool
    {
        return $this !== self::Pendiente;
    }
}
