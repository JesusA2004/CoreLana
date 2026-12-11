<?php

namespace App\Nucleo\Dinero;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Punto único de aritmética decimal del sistema (precisión arbitraria, brick/math).
 *
 * Reglas (ver docs/motor-financiero.md):
 *  - Prohibido float/double para dinero, tasas o factores, en PHP y en PostgreSQL.
 *  - Montos contabilizables (moneda):       NUMERIC(24,2)   -> ESCALA_MONTO (unidad mínima de la moneda).
 *  - Tasas (fracción: 0.60 = 60 % anual):   NUMERIC(20,12)  -> ESCALA_TASA.
 *  - Devengos / acumulados de alta precisión: NUMERIC(30,12) -> ESCALA_ACUMULADO.
 *  - Cálculos intermedios en memoria (factores, potencias, divisiones): ESCALA_INTERMEDIA.
 *  - El redondeo monetario ocurre solo en los puntos definidos por el producto,
 *    con el modo configurado (por defecto HalfUp, "redondeo comercial").
 *  - Las diferencias de redondeo se absorben en la última cuota de forma explícita.
 */
final class Decimal
{
    public const ESCALA_MONTO = 2;

    public const ESCALA_TASA = 12;

    public const ESCALA_ACUMULADO = 12;

    public const ESCALA_INTERMEDIA = 20;

    public const REDONDEO_POR_DEFECTO = RoundingMode::HalfUp;

    /**
     * Crea un BigDecimal desde string/int/BigNumber. Los float se rechazan por tipo.
     */
    public static function de(BigNumber|int|string|null $valor): BigDecimal
    {
        if ($valor === null || $valor === '') {
            return BigDecimal::zero();
        }

        if ($valor instanceof BigDecimal) {
            return $valor;
        }

        if (is_string($valor) && ! preg_match('/^-?\d+(\.\d+)?$/', trim($valor))) {
            throw new InvalidArgumentException("Valor decimal inválido: [{$valor}]");
        }

        return BigDecimal::of(is_string($valor) ? trim($valor) : $valor);
    }

    /**
     * Guardia para entradas no tipadas (p. ej. JSON). Lanza si recibe float.
     */
    public static function desdeEntrada(mixed $valor): BigDecimal
    {
        if (is_float($valor)) {
            throw new InvalidArgumentException('No se aceptan valores float para cantidades financieras; envíe una cadena decimal.');
        }

        if (! is_int($valor) && ! is_string($valor) && ! $valor instanceof BigNumber && $valor !== null) {
            throw new InvalidArgumentException('Tipo no soportado para cantidad decimal.');
        }

        return self::de($valor);
    }

    public static function monto(BigNumber|int|string|null $valor, RoundingMode $modo = self::REDONDEO_POR_DEFECTO): BigDecimal
    {
        return self::de($valor)->toScale(self::ESCALA_MONTO, $modo);
    }

    public static function tasa(BigNumber|int|string|null $valor): BigDecimal
    {
        return self::de($valor)->toScale(self::ESCALA_TASA, RoundingMode::HalfEven);
    }

    public static function acumulado(BigNumber|int|string|null $valor): BigDecimal
    {
        return self::de($valor)->toScale(self::ESCALA_ACUMULADO, RoundingMode::HalfEven);
    }

    public static function intermedio(BigNumber|int|string|null $valor): BigDecimal
    {
        return self::de($valor)->toScale(self::ESCALA_INTERMEDIA, RoundingMode::HalfEven);
    }

    /**
     * División con escala intermedia (nunca pierde precisión por defecto del runtime).
     *
     * @param  int<0, max>  $escala
     */
    public static function dividir(BigNumber|int|string $a, BigNumber|int|string $b, int $escala = self::ESCALA_INTERMEDIA): BigDecimal
    {
        return self::de($a)->dividedBy(self::de($b), $escala, RoundingMode::HalfEven);
    }

    /**
     * Representación canónica para persistir/serializar (sin notación científica).
     *
     * @param  int<0, max>  $escala
     */
    public static function texto(BigNumber|int|string|null $valor, int $escala = self::ESCALA_MONTO, RoundingMode $modo = self::REDONDEO_POR_DEFECTO): string
    {
        return (string) self::de($valor)->toScale($escala, $modo);
    }

    public static function cero(): BigDecimal
    {
        return BigDecimal::zero();
    }

    /**
     * @param  iterable<BigNumber|int|string|null>  $valores
     */
    public static function sumar(iterable $valores): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($valores as $v) {
            $total = $total->plus(self::de($v));
        }

        return $total;
    }

    public static function max(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isGreaterThanOrEqualTo($b) ? $a : $b;
    }

    public static function min(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->isLessThanOrEqualTo($b) ? $a : $b;
    }

    public static function modoRedondeo(string $nombre): RoundingMode
    {
        return match (strtoupper($nombre)) {
            'HALF_UP', 'COMERCIAL' => RoundingMode::HalfUp,
            'HALF_EVEN', 'BANCARIO' => RoundingMode::HalfEven,
            'UP', 'ARRIBA' => RoundingMode::Up,
            'DOWN', 'TRUNCAR' => RoundingMode::Down,
            'CEILING', 'TECHO' => RoundingMode::Ceiling,
            'FLOOR', 'PISO' => RoundingMode::Floor,
            default => throw new InvalidArgumentException("Modo de redondeo desconocido: {$nombre}"),
        };
    }
}
