<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Resultado de una consulta a buró (la fila nace en su estado final: es inmutable).
 */
enum EstadoConsultaBuro: string
{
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
