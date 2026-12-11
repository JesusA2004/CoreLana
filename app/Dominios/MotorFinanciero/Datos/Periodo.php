<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Periodo de cálculo de una cuota: de $fechaInicio (exclusiva) a $fechaVencimiento (inclusiva).
 * $fraccion solo se usa con la convención Periodica: 1 = periodo completo; un periodo
 * irregular (p. ej. tras un abono anticipado a mitad de periodo) usa días_restantes/días_periodo.
 */
final readonly class Periodo
{
    public BigDecimal $fraccion;

    public function __construct(
        public int $numero,
        public DateTimeImmutable $fechaInicio,
        public DateTimeImmutable $fechaVencimiento,
        ?BigDecimal $fraccion = null,
        public ?DateTimeImmutable $fechaNominal = null,
    ) {
        $this->fraccion = $fraccion ?? Decimal::de(1);
    }
}
