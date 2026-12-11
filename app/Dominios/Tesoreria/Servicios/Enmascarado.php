<?php

namespace App\Dominios\Tesoreria\Servicios;

/**
 * Enmascarado de datos bancarios: solo los últimos 4 dígitos visibles.
 *   CLABE 002180700123456781 -> **************6781
 */
final class Enmascarado
{
    public static function ultimos4(?string $ultimos4, int $largo): ?string
    {
        if ($ultimos4 === null || $ultimos4 === '') {
            return null;
        }

        return str_repeat('*', max($largo - strlen($ultimos4), 0)).$ultimos4;
    }
}
