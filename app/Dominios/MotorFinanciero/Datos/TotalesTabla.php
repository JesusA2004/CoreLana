<?php

namespace App\Dominios\MotorFinanciero\Datos;

use Brick\Math\BigDecimal;

final readonly class TotalesTabla
{
    /**
     * @param  array<string, BigDecimal>  $conceptos  monto por código de concepto (sin IVA)
     */
    public function __construct(
        public BigDecimal $capital,
        public BigDecimal $interes,
        public BigDecimal $ivaInteres,
        public BigDecimal $interesCapitalizado,
        public array $conceptos,
        public BigDecimal $ivaConceptos,
        public BigDecimal $totalIva,
        public BigDecimal $totalPagos,
        public BigDecimal $cargosIniciales,
        public BigDecimal $ivaCargosIniciales,
    ) {}

    /**
     * @param  list<Cuota>  $cuotas
     * @param  list<CargoInicialCalculado>  $cargosIniciales
     */
    public static function desde(array $cuotas, array $cargosIniciales = []): self
    {
        $cero = BigDecimal::zero()->toScale(2);
        $capital = $interes = $ivaInteres = $capitalizado = $ivaConceptos = $total = $cero;
        $conceptos = [];
        foreach ($cuotas as $c) {
            $capital = $capital->plus($c->capital);
            $interes = $interes->plus($c->interes);
            $ivaInteres = $ivaInteres->plus($c->ivaInteres);
            $capitalizado = $capitalizado->plus($c->interesCapitalizado);
            $total = $total->plus($c->total);
            foreach ($c->conceptos as $mc) {
                $conceptos[$mc->codigo] = ($conceptos[$mc->codigo] ?? $cero)->plus($mc->monto);
                $ivaConceptos = $ivaConceptos->plus($mc->iva);
            }
        }

        $cargos = $ivaCargos = $cero;
        foreach ($cargosIniciales as $ci) {
            $cargos = $cargos->plus($ci->concepto->monto);
            $ivaCargos = $ivaCargos->plus($ci->concepto->iva);
        }

        return new self(
            $capital,
            $interes,
            $ivaInteres,
            $capitalizado,
            $conceptos,
            $ivaConceptos,
            $ivaInteres->plus($ivaConceptos),
            $total,
            $cargos,
            $ivaCargos,
        );
    }
}
