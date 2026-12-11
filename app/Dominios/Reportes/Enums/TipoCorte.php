<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Enums;

/** Tipo de corte (ADR 0005). Cada FuenteMovimientosCorte declara a qué tipo asigna sus movimientos. */
enum TipoCorte: string
{
    case Cartera = 'cartera';
    case Cobranza = 'cobranza';
    case Caja = 'caja';
    case Contable = 'contable';

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
