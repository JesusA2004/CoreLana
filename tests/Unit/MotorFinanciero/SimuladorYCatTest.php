<?php

use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\ReglaTasa;
use App\Dominios\MotorFinanciero\Datos\SolicitudSimulacion;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Excepciones\ReglaTasaNoEncontrada;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraCat;
use App\Dominios\MotorFinanciero\Servicios\SimuladorCredito;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/*
 * CAT: valores de referencia calculados con la TIR independiente en racionales
 * (referencia/referencia_independiente.py, función cats()) y casos exactos a mano.
 */

it('calcula TIR y CAT exactos en flujos construidos a mano', function () {
    $cat = new CalculadoraCat;
    // 1000 recibido, pago único 1100 al año (p=1): TIR 10 %, CAT 10.0 %
    $a = $cat->calcular(BigDecimal::of('1000'), [BigDecimal::of('1100')], 1);
    expect((string) $a->tasaPeriodica)->toBe('0.100000000000');
    expect((string) $a->catPorcentaje)->toBe('10.0');
    // 1000 recibido, pago 1210 al segundo semestre (p=2): TIR 10 % semestral, CAT = 1.1² − 1 = 21.0 %
    $b = $cat->calcular(BigDecimal::of('1000'), [BigDecimal::zero(), BigDecimal::of('1210')], 2);
    expect((string) $b->tasaPeriodica)->toBe('0.100000000000');
    expect((string) $b->cat)->toBe('0.210000000000');
    // Sin costo: 1000 = 500 + 500 → 0 ; costo negativo: 1000 → 900: −10 %
    expect((string) $cat->calcular(BigDecimal::of('1000'), [BigDecimal::of('500'), BigDecimal::of('500')], 12)->catPorcentaje)->toBe('0.0');
    expect((string) $cat->calcular(BigDecimal::of('1000'), [BigDecimal::of('900')], 1)->catPorcentaje)->toBe('-10.0');
});

it('simula crédito mensual con tasa fija y CAT', function () {
    // Tabla 10,000 / 12 % / 12 → cuota 888.49 ; TIR de referencia 0.0100000955… mensual ; CAT 12.68 % → 12.7
    $r = (new SimuladorCredito)->simular(new SolicitudSimulacion('10000', 12, Frecuencia::Mensual, MetodoAmortizacion::CuotaNivelada, '2026-01-31', tasaAnual: '0.12'));

    expect((string) $r->tabla->cuotaNivelada)->toBe('888.49');
    expect((string) $r->tabla->totales->interes)->toBe('661.86');
    expect((string) $r->tabla->totales->totalPagos)->toBe('10661.86');
    expect($r->reglaAplicada)->toBeNull();
    expect((string) $r->cat?->catPorcentaje)->toBe('12.7');
    expect((string) $r->cat?->tasaPeriodica->toScale(9, RoundingMode::HalfUp))->toBe('0.010000096');
    expect($r->notaCat)->toContain('Banxico');
});

it('incluye la comisión descontada (sin IVA) en el CAT', function () {
    // Recibido 10000 − 200 = 9800 ; mismos pagos sin IVA ; TIR ref 0.0132122… ; CAT 17.059 % → 17.1
    $apertura = new ConceptoConfigurado('apertura', TipoConcepto::Comision, BaseCalculoConcepto::PorcentajeMonto, '0.02', PeriodicidadConcepto::AlDesembolso);
    $r = (new SimuladorCredito)->simular(new SolicitudSimulacion('10000', 12, Frecuencia::Mensual, MetodoAmortizacion::CuotaNivelada, '2026-01-31',
        tasaAnual: '0.12', conceptos: [$apertura], tasaIva: '0.16'));

    expect((string) $r->tabla->desembolsoNeto)->toBe('9768.00');
    expect((string) $r->cat?->catPorcentaje)->toBe('17.1');
});

it('simula microcrédito semanal de interés global resolviendo la tasa por reglas', function () {
    // Regla para ciclo ≥ 1 y montos 5,000–20,000 semanales: 104 % → cuota 825 (625 + 200) ; TIR ref 0.0347021… ; CAT 489.4 %
    $reglas = [
        new ReglaTasa(1, 10, '1.20', montoMinimo: '1000', montoMaximo: '4999.99'),
        new ReglaTasa(2, 10, '1.04', montoMinimo: '5000', montoMaximo: '20000', frecuencias: [Frecuencia::Semanal], cicloMinimo: 1),
    ];
    $r = (new SimuladorCredito)->simular(new SolicitudSimulacion('10000', 16, Frecuencia::Semanal, MetodoAmortizacion::InteresGlobal, '2026-01-05',
        reglas: $reglas, ciclo: 2));

    expect($r->reglaAplicada?->id)->toBe(2);
    expect((string) $r->tasaAnualAplicada)->toBe('1.04');
    expect(array_unique(array_map(fn ($c) => (string) $c->total, $r->tabla->cuotas)))->toBe(['825.00']);
    expect((string) $r->cat?->catPorcentaje)->toBe('489.4');
});

it('propaga la falta de regla aplicable y exige tasa o reglas', function () {
    expect(fn () => (new SimuladorCredito)->simular(new SolicitudSimulacion('100', 4, Frecuencia::Semanal, MetodoAmortizacion::CuotaNivelada, '2026-01-05',
        reglas: [new ReglaTasa(1, 1, '0.5', montoMinimo: '1000')])))->toThrow(ReglaTasaNoEncontrada::class);
    expect(fn () => new SolicitudSimulacion('100', 4, Frecuencia::Semanal, MetodoAmortizacion::CuotaNivelada, '2026-01-05'))->toThrow(ExcepcionMotorFinanciero::class);
});

it('omite el CAT si no se solicita', function () {
    $r = (new SimuladorCredito)->simular(new SolicitudSimulacion('1000', 3, Frecuencia::Mensual, MetodoAmortizacion::CuotaNivelada, '2026-01-31', tasaAnual: '0.3', calcularCat: false));
    expect($r->cat)->toBeNull();
});
