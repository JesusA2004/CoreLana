<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;

/**
 * Concepto adicional configurado en el producto: comisión por apertura, cargo inicial,
 * cargo periódico, seguro, etc.
 *
 * $valor: monto en moneda (MontoFijo) o fracción (0.02 = 2 %) para las bases porcentuales.
 * $causaIva: si true se calcula IVA con la tasa de IVA de la tabla.
 */
final readonly class ConceptoConfigurado
{
    public BigDecimal $valor;

    public Redondeo $redondeo;

    public function __construct(
        public string $codigo,
        public TipoConcepto $tipo,
        public BaseCalculoConcepto $base,
        BigDecimal|string|int $valor,
        public PeriodicidadConcepto $periodicidad = PeriodicidadConcepto::PorCuota,
        public bool $causaIva = true,
        public TratamientoCargoInicial $tratamientoInicial = TratamientoCargoInicial::DescontadoDelDesembolso,
        ?Redondeo $redondeo = null,
    ) {
        $this->valor = Decimal::desdeEntrada($valor);
        $this->redondeo = $redondeo ?? Redondeo::comercial();

        if ($this->valor->isNegative()) {
            throw new ExcepcionMotorFinanciero("El concepto [{$codigo}] no puede tener valor negativo.");
        }
        if (in_array($tipo, [TipoConcepto::Capital, TipoConcepto::InteresOrdinario, TipoConcepto::InteresMoratorio], true) || $tipo->esIva()) {
            throw new ExcepcionMotorFinanciero("El tipo [{$tipo->value}] no es un concepto configurable.");
        }
        if ($codigo === '') {
            throw new ExcepcionMotorFinanciero('El concepto configurado requiere código.');
        }
    }
}
