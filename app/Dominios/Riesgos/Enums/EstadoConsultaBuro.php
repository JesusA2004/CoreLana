<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Estado de una consulta a buró: pendiente -> exitosa | sin_hit | fallida (una sola vez; luego inmutable).
 */
enum EstadoConsultaBuro: string
{
    case Pendiente = 'pendiente';
    case Exitosa = 'exitosa';
    case SinHit = 'sin_hit';
    case Fallida = 'fallida';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
