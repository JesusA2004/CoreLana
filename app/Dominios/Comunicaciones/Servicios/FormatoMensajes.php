<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Formato de montos y fechas para mensajes (sin float: montos con brick/math).
 */
final class FormatoMensajes
{
    public static function moneda(string $monto): string
    {
        try {
            $valor = BigDecimal::of($monto)->toScale(2, RoundingMode::HalfUp);
        } catch (MathException) {
            return $monto;
        }

        $negativo = $valor->isNegative();
        [$entero, $decimales] = explode('.', (string) $valor->abs());
        $agrupado = ltrim(strrev(implode(',', str_split(strrev($entero), 3))), ',');

        return ($negativo ? '-' : '').'$'.$agrupado.'.'.$decimales;
    }

    public static function fecha(string $fecha): string
    {
        return CarbonImmutable::parse($fecha)->format('d/m/Y');
    }
}
