<?php

namespace App\Dominios\Originacion\Datos;

use Brick\Math\BigDecimal;

final readonly class ResultadoCapacidadPago
{
    public function __construct(
        public BigDecimal $ingresoTotal,
        public BigDecimal $egresoTotal,
        public BigDecimal $ingresoDisponible,
        public BigDecimal $cuotaPeriodica,
        public BigDecimal $cuotaMensual,
        public BigDecimal $ratioMaximo,
        public BigDecimal $capacidadPago,
        public ?BigDecimal $ratioCuotaIngreso,
        public bool $cumple,
    ) {}
}
