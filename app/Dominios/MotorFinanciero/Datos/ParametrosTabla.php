<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;

/**
 * Entrada del generador de tabla de amortización.
 *
 * $monto:            monto solicitado (escala ≤ 2).
 * $tasaAnual:        tasa anual nominal ordinaria como fracción (0.60 = 60 %), escala ≤ 12, sin IVA.
 * $tasaIva:          tasa de IVA (0.16); 0 = exento.
 * $ivaSobreInteres:  si el interés ordinario causa IVA.
 * $cuotaIncluyeIva:  solo CuotaNivelada: nivela capital + interés + IVA del interés (cuota total fija).
 */
final readonly class ParametrosTabla
{
    public BigDecimal $monto;

    public BigDecimal $tasaAnual;

    public BigDecimal $tasaIva;

    public ConfiguracionRedondeo $redondeo;

    /**
     * @param  list<ConceptoConfigurado>  $conceptos
     */
    public function __construct(
        BigDecimal|string|int $monto,
        BigDecimal|string|int $tasaAnual,
        public MetodoAmortizacion $metodo,
        public ConfiguracionCalendario $calendario,
        public ConvencionDias $convencion = ConvencionDias::Periodica,
        BigDecimal|string|int $tasaIva = 0,
        public bool $ivaSobreInteres = true,
        public array $conceptos = [],
        public ?PeriodoGracia $gracia = null,
        ?ConfiguracionRedondeo $redondeo = null,
        public bool $cuotaIncluyeIva = false,
    ) {
        $this->monto = Montos::dinero($monto, 'monto');
        $this->tasaAnual = Montos::exacto($tasaAnual, Decimal::ESCALA_TASA, 'tasa anual');
        $this->tasaIva = Montos::exacto($tasaIva, Decimal::ESCALA_TASA, 'tasa de IVA');
        $this->redondeo = $redondeo ?? new ConfiguracionRedondeo;

        if (! $this->monto->isPositive()) {
            throw new ExcepcionMotorFinanciero('El monto debe ser mayor que cero.');
        }
        if ($this->tasaAnual->isNegative() || $this->tasaIva->isNegative()) {
            throw new ExcepcionMotorFinanciero('Las tasas no pueden ser negativas.');
        }
        if ($gracia !== null && $gracia->periodos >= $calendario->plazo) {
            throw new ExcepcionMotorFinanciero('Los periodos de gracia deben ser menores al plazo.');
        }
        $codigos = [];
        foreach ($conceptos as $c) {
            if (isset($codigos[$c->codigo])) {
                throw new ExcepcionMotorFinanciero("Concepto duplicado [{$c->codigo}].");
            }
            $codigos[$c->codigo] = true;
        }
    }

    public function periodosGracia(): int
    {
        return $this->gracia === null ? 0 : $this->gracia->periodos;
    }
}
