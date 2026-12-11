<?php

namespace App\Dominios\Originacion\Enums;

use Brick\Math\BigDecimal;

enum OperadorRegla: string
{
    case Menor = 'lt';
    case MenorOIgual = 'lte';
    case Mayor = 'gt';
    case MayorOIgual = 'gte';
    case Igual = 'eq';
    case Distinto = 'neq';

    public function evaluar(BigDecimal $observado, BigDecimal $umbral): bool
    {
        $c = $observado->compareTo($umbral);

        return match ($this) {
            self::Menor => $c < 0,
            self::MenorOIgual => $c <= 0,
            self::Mayor => $c > 0,
            self::MayorOIgual => $c >= 0,
            self::Igual => $c === 0,
            self::Distinto => $c !== 0,
        };
    }
}
