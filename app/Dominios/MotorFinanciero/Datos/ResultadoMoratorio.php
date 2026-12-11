<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

final readonly class ResultadoMoratorio
{
    /**
     * @param  list<MoratorioCuota>  $detalle
     */
    public function __construct(
        public array $detalle,
        public BigDecimal $interes,
        public BigDecimal $iva,
    ) {}

    public function total(): BigDecimal
    {
        return $this->interes->plus($this->iva);
    }
}
