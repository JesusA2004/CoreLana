<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Revisión humana de una coincidencia con lista de control: pendiente -> descartada | confirmada.
 */
enum EstadoCoincidencia: string
{
    case Pendiente = 'pendiente';
    case Descartada = 'descartada';
    case Confirmada = 'confirmada';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
