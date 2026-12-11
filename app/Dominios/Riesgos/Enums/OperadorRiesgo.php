<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

use Brick\Math\BigDecimal;

/**
 * Operador de comparación de una regla de política: la regla expresa la condición que DEBE cumplirse
 * (p. ej. score >= 600); si no se cumple aplica su resultado de incumplimiento.
 */
enum OperadorRiesgo: string
{
    case MayorOIgual = '>=';
    case MenorOIgual = '<=';
    case Mayor = '>';
    case Menor = '<';
    case Igual = '=';
    case Distinto = '!=';

    public function cumple(BigDecimal $observado, BigDecimal $umbral): bool
    {
        $c = $observado->compareTo($umbral);

        return match ($this) {
            self::MayorOIgual => $c >= 0,
            self::MenorOIgual => $c <= 0,
            self::Mayor => $c > 0,
            self::Menor => $c < 0,
            self::Igual => $c === 0,
            self::Distinto => $c !== 0,
        };
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
