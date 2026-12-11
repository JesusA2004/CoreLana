<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Ciclo de vida de una versión de política: borrador -> publicada -> retirada.
 */
enum EstadoPolitica: string
{
    case Borrador = 'borrador';
    case Publicada = 'publicada';
    case Retirada = 'retirada';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
