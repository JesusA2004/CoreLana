<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use Brick\Math\BigDecimal;

/**
 * Importe de un concepto configurado dentro de una cuota (o al desembolso) y su IVA.
 */
final readonly class MontoConcepto
{
    public function __construct(
        public string $codigo,
        public TipoConcepto $tipo,
        public BigDecimal $monto,
        public BigDecimal $iva,
    ) {}

    public function total(): BigDecimal
    {
        return $this->monto->plus($this->iva);
    }
}
