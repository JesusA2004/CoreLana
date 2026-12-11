<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;

/**
 * Configuración del interés moratorio.
 *
 * Tasa: o bien $tasaAnual (moratoria explícita), o bien $factorSobreOrdinaria × $tasaOrdinariaAnual
 * (p. ej. factor 2 = "el doble de la ordinaria"). Exactamente una de las dos formas.
 * Convención: Periodica se trata como Real360 para el cálculo diario.
 * $capitalizable = false (por defecto): interés simple sobre la base. true: capitalización diaria.
 */
final readonly class ParametrosMoratorio
{
    public BigDecimal $tasaAnualEfectiva;

    public BigDecimal $tasaIva;

    public Redondeo $redondeo;

    public Redondeo $redondeoIva;

    public function __construct(
        BigDecimal|string|int|null $tasaAnual = null,
        BigDecimal|string|int|null $factorSobreOrdinaria = null,
        BigDecimal|string|int|null $tasaOrdinariaAnual = null,
        public ConvencionDias $convencion = ConvencionDias::Real360,
        public BaseMoratorio $base = BaseMoratorio::CapitalVencido,
        BigDecimal|string|int $tasaIva = 0,
        public bool $causaIva = true,
        public bool $capitalizable = false,
        ?Redondeo $redondeo = null,
        ?Redondeo $redondeoIva = null,
    ) {
        if (($tasaAnual === null) === ($factorSobreOrdinaria === null)) {
            throw new ExcepcionMotorFinanciero('Indique tasa moratoria anual o factor sobre la ordinaria (solo una).');
        }
        if ($tasaAnual !== null) {
            $this->tasaAnualEfectiva = Montos::exacto($tasaAnual, Decimal::ESCALA_TASA, 'tasa moratoria');
        } else {
            if ($tasaOrdinariaAnual === null) {
                throw new ExcepcionMotorFinanciero('El factor sobre la ordinaria requiere la tasa ordinaria anual.');
            }
            $this->tasaAnualEfectiva = Montos::exacto($factorSobreOrdinaria, Decimal::ESCALA_TASA, 'factor moratorio')
                ->multipliedBy(Montos::exacto($tasaOrdinariaAnual, Decimal::ESCALA_TASA, 'tasa ordinaria'));
        }
        if ($this->tasaAnualEfectiva->isNegative()) {
            throw new ExcepcionMotorFinanciero('La tasa moratoria no puede ser negativa.');
        }
        $this->tasaIva = Montos::exacto($tasaIva, Decimal::ESCALA_TASA, 'tasa de IVA');
        $this->redondeo = $redondeo ?? Redondeo::comercial();
        $this->redondeoIva = $redondeoIva ?? Redondeo::comercial();
    }
}
