<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Tipos de lista de control PLD.
 */
enum TipoListaControl: string
{
    case Interna = 'interna';
    case ListaNegra = 'lista_negra';
    case Pep = 'pep';
    case Ofac = 'ofac';
    case Uif = 'uif';
    case Otra = 'otra';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
