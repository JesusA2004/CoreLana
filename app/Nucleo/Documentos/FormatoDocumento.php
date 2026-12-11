<?php

namespace App\Nucleo\Documentos;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Formato de cifras para vistas PDF sin pasar por float (number_format convierte a float).
 * Uso en Blade: {{ \App\Nucleo\Documentos\FormatoDocumento::moneda($monto) }}
 */
final class FormatoDocumento
{
    /**
     * @param  int<0, max>  $decimales
     */
    public static function numero(BigDecimal|string|null $valor, int $decimales = 2): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }
        $d = BigDecimal::of($valor)->toScale($decimales, RoundingMode::HalfUp);
        $negativo = $d->isNegative();
        $texto = (string) $d->abs();
        [$entero, $fraccion] = array_pad(explode('.', $texto, 2), 2, '');
        $entero = ltrim(strrev(implode(',', str_split(strrev($entero), 3))), ',');

        return ($negativo ? '-' : '').$entero.($decimales > 0 ? '.'.$fraccion : '');
    }

    public static function moneda(BigDecimal|string|null $valor, string $simbolo = '$'): string
    {
        return $valor === null || $valor === '' ? '—' : $simbolo.self::numero($valor);
    }

    /**
     * Tasa expresada como fracción (0.12) → "12.00 %".
     *
     * @param  int<0, max>  $decimales
     */
    public static function porcentaje(BigDecimal|string|null $fraccion, int $decimales = 2): string
    {
        return $fraccion === null || $fraccion === '' ? '—' : self::numero(BigDecimal::of($fraccion)->multipliedBy(100), $decimales).' %';
    }
}
