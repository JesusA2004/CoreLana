<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use Brick\Math\BigDecimal;

/**
 * Invariante: totalAplicado + excedente = monto del pago (exacto).
 * $excedente es el sobrante no aplicable a adeudos (anticipo / abono a capital).
 */
final readonly class ResultadoAplicacionPago
{
    /**
     * @param  list<AplicacionConcepto>  $aplicaciones
     */
    public function __construct(
        public BigDecimal $montoPago,
        public array $aplicaciones,
        public BigDecimal $totalAplicado,
        public BigDecimal $excedente,
    ) {}

    public function aplicadoA(TipoConcepto $tipo, ?int $numeroCuota = null): BigDecimal
    {
        $total = BigDecimal::zero()->toScale(2);
        foreach ($this->aplicaciones as $a) {
            if ($a->tipo === $tipo && ($numeroCuota === null || $a->numeroCuota === $numeroCuota)) {
                $total = $total->plus($a->monto);
            }
        }

        return $total;
    }
}
