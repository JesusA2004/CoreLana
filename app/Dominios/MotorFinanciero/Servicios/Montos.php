<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;

/**
 * Validaciones y utilidades de cantidades del motor.
 */
final class Montos
{
    /**
     * Normaliza una entrada a la escala indicada SIN redondear: si trae más decimales
     * significativos que $escala, falla (el redondeo de entradas es decisión del llamador).
     *
     * @param  int<0, max>  $escala
     */
    public static function exacto(mixed $valor, int $escala, string $nombre): BigDecimal
    {
        $decimal = Decimal::desdeEntrada($valor);
        try {
            return $decimal->getScale() > $escala
                ? $decimal->toScale($escala, RoundingMode::Unnecessary)
                : $decimal;
        } catch (RoundingNecessaryException) {
            throw new ExcepcionMotorFinanciero("El valor [{$nombre}] admite como máximo {$escala} decimales: [{$decimal}].");
        }
    }

    /**
     * Monto monetario exacto con escala 2.
     */
    public static function dinero(mixed $valor, string $nombre): BigDecimal
    {
        return self::exacto($valor, Decimal::ESCALA_MONTO, $nombre)->toScale(Decimal::ESCALA_MONTO);
    }

    /**
     * Potencia entera no negativa por cuadrados sucesivos, truncando cada paso a $escala
     * (HalfEven) para que el tamaño de los números no crezca sin límite.
     *
     * @param  int<0, max>  $escala
     */
    public static function potencia(BigDecimal $base, int $exponente, int $escala = Decimal::ESCALA_INTERMEDIA): BigDecimal
    {
        if ($exponente < 0) {
            throw new ExcepcionMotorFinanciero('Exponente negativo no soportado.');
        }
        $resultado = BigDecimal::one();
        $factor = $base;
        while ($exponente > 0) {
            if ($exponente & 1) {
                $resultado = $resultado->multipliedBy($factor)->toScale($escala, RoundingMode::HalfEven);
            }
            $exponente >>= 1;
            if ($exponente > 0) {
                $factor = $factor->multipliedBy($factor)->toScale($escala, RoundingMode::HalfEven);
            }
        }

        return $resultado->toScale($escala, RoundingMode::HalfEven);
    }

    public static function cero(): BigDecimal
    {
        return BigDecimal::zero()->toScale(Decimal::ESCALA_MONTO);
    }
}
