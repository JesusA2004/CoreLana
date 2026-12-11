<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use Brick\Math\BigDecimal;

/**
 * Porción de un pago aplicada a un concepto de una cuota.
 */
final readonly class AplicacionConcepto
{
    public function __construct(
        public int $numeroCuota,
        public TipoConcepto $tipo,
        public string $codigo,
        public BigDecimal $monto,
        public BigDecimal $pendienteDespues,
    ) {}
}
