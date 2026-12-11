<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Regla de redondeo monetario de un punto de cálculo: escala (0, 1 o 2 decimales) y modo.
 * El resultado siempre se expresa con escala 2 (unidad mínima de moneda).
 * Ejemplo: escala 0 + Up = redondear cuota al peso siguiente.
 */
final readonly class Redondeo
{
    public function __construct(
        public int $escala = Decimal::ESCALA_MONTO,
        public RoundingMode $modo = RoundingMode::HalfUp,
    ) {
        if ($escala < 0 || $escala > Decimal::ESCALA_MONTO) {
            throw new ExcepcionMotorFinanciero("Escala de redondeo monetario inválida [{$escala}]; se admite 0 a 2.");
        }
        if ($modo === RoundingMode::Unnecessary) {
            throw new ExcepcionMotorFinanciero('El modo de redondeo monetario no puede ser Unnecessary.');
        }
    }

    public static function comercial(): self
    {
        return new self(Decimal::ESCALA_MONTO, RoundingMode::HalfUp);
    }

    public function aplicar(BigDecimal $valor): BigDecimal
    {
        return $valor->toScale(max(0, $this->escala), $this->modo)->toScale(Decimal::ESCALA_MONTO);
    }
}
