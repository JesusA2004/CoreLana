<?php

use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionRedondeo;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\PeriodoGracia;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use Brick\Math\BigDecimal;

/*
 * Ayudantes compartidos por las pruebas del motor financiero (no contienen lógica de cálculo:
 * solo construyen entradas y verifican invariantes estructurales).
 */

if (! function_exists('mf_parametros')) {
    /**
     * @param  list<ConceptoConfigurado>  $conceptos
     */
    function mf_parametros(
        string $monto,
        string $tasa,
        MetodoAmortizacion $metodo,
        Frecuencia $frecuencia,
        int $plazo,
        string $desembolso = '2026-01-31',
        ?string $primerPago = null,
        ConvencionDias $convencion = ConvencionDias::Periodica,
        string $iva = '0',
        array $conceptos = [],
        ?PeriodoGracia $gracia = null,
        ?ConfiguracionRedondeo $redondeo = null,
        bool $cuotaIncluyeIva = false,
        bool $ivaSobreInteres = true,
    ): ParametrosTabla {
        return new ParametrosTabla(
            $monto,
            $tasa,
            $metodo,
            new ConfiguracionCalendario($frecuencia, $plazo, $desembolso, $primerPago),
            $convencion,
            $iva,
            $ivaSobreInteres,
            $conceptos,
            $gracia,
            $redondeo,
            $cuotaIncluyeIva,
        );
    }

    function mf_generar(ParametrosTabla $p): TablaAmortizacion
    {
        return (new GeneradorTablaAmortizacion)->generar($p);
    }

    /**
     * Columna de la tabla como lista de cadenas.
     *
     * @return list<string>
     */
    function mf_columna(TablaAmortizacion $t, string $campo): array
    {
        return array_map(fn ($c) => (string) $c->{$campo}, $t->cuotas);
    }

    /**
     * Invariantes estructurales que toda tabla debe cumplir.
     */
    function mf_invariantes(TablaAmortizacion $t): void
    {
        $sumaCapital = BigDecimal::zero();
        $sumaCapitalizado = BigDecimal::zero();
        $anterior = null;
        foreach ($t->cuotas as $c) {
            foreach (['saldoInicial', 'capital', 'interes', 'ivaInteres', 'total', 'saldoFinal', 'interesCapitalizado'] as $campo) {
                expect($c->{$campo}->isNegative())->toBeFalse("{$campo} negativo en cuota {$c->numero}");
                expect($c->{$campo}->getScale())->toBe(2);
            }
            foreach ($c->conceptos as $mc) {
                expect($mc->monto->isNegative() || $mc->iva->isNegative())->toBeFalse();
            }
            if ($anterior !== null) {
                expect((string) $c->saldoInicial)->toBe((string) $anterior->saldoFinal);
                expect($c->fechaInicio == $anterior->fechaVencimiento)->toBeTrue();
            }
            expect((string) $c->saldoFinal)->toBe((string) $c->saldoInicial->minus($c->capital)->plus($c->interesCapitalizado));
            $esperadoTotal = $c->capital->plus($c->interes)->plus($c->ivaInteres)->plus($c->montoConceptos())->plus($c->ivaConceptos());
            expect((string) $c->total)->toBe((string) $esperadoTotal);
            expect($c->fechaVencimiento > $c->fechaInicio)->toBeTrue();
            $sumaCapital = $sumaCapital->plus($c->capital);
            $sumaCapitalizado = $sumaCapitalizado->plus($c->interesCapitalizado);
            $anterior = $c;
        }
        expect((string) $t->cuotas[0]->saldoInicial)->toBe((string) $t->principal);
        expect($anterior?->saldoFinal->isZero())->toBeTrue();
        expect($sumaCapital->isEqualTo($t->principal->plus($sumaCapitalizado)))->toBeTrue('Σ capital ≠ principal + capitalizado');
        expect($t->totales->capital->isEqualTo($sumaCapital))->toBeTrue();
    }
}
