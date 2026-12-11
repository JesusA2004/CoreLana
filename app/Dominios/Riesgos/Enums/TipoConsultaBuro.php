<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Producto consultado al buró.
 */
enum TipoConsultaBuro: string
{
    case Prospector = 'prospector';
    case InformeCompleto = 'informe_completo';
    case Score = 'score';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
