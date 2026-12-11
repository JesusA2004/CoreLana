<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Renglón de la tabla de amortización. Todos los montos con escala 2.
 *
 * Invariantes:
 *   total       = capital + interes + ivaInteres + Σ (conceptos.monto + conceptos.iva)
 *   saldoFinal  = saldoInicial − capital + interesCapitalizado
 * $interes es el interés EXIGIBLE en esta cuota (incluye, si aplica, el interés diferido de la gracia).
 * $interesCapitalizado es el interés del periodo que no se cobra y se suma al saldo (gracia).
 */
final readonly class Cuota
{
    /**
     * @param  list<MontoConcepto>  $conceptos
     */
    public function __construct(
        public int $numero,
        public DateTimeImmutable $fechaInicio,
        public DateTimeImmutable $fechaVencimiento,
        public int $dias,
        public BigDecimal $saldoInicial,
        public BigDecimal $capital,
        public BigDecimal $interes,
        public BigDecimal $ivaInteres,
        public array $conceptos,
        public BigDecimal $total,
        public BigDecimal $saldoFinal,
        public BigDecimal $interesCapitalizado,
        public bool $esGracia = false,
    ) {}

    public function montoConceptos(): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->conceptos as $c) {
            $total = $total->plus($c->monto);
        }

        return $total;
    }

    public function ivaConceptos(): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($this->conceptos as $c) {
            $total = $total->plus($c->iva);
        }

        return $total;
    }

    /**
     * Importe de la cuota sin ningún IVA (útil para el CAT).
     */
    public function totalSinIva(): BigDecimal
    {
        return $this->total->minus($this->ivaInteres)->minus($this->ivaConceptos());
    }
}
