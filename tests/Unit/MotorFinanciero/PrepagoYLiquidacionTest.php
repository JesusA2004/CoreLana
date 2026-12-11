<?php

require_once __DIR__.'/Ayudantes.php';

use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Datos\PeriodoGracia;
use App\Dominios\MotorFinanciero\Datos\SolicitudLiquidacion;
use App\Dominios\MotorFinanciero\Datos\SolicitudPrepago;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraPrepago;
use App\Dominios\MotorFinanciero\Servicios\CotizadorLiquidacion;
use Brick\Math\BigDecimal;

/*
 * Crédito base: 10,000 al 12 % anual, mensual, 12 cuotas, desembolso 31-ene-2026, cuota 888.49.
 * Cuotas 1–3 pagadas; la cuota 4 corre del 30-abr al 31-may (31 días) con saldo inicial 7,610.80.
 * Esperados de las tablas recalculadas: referencia/referencia_independiente.py, función prepagos().
 */

function mf_base(string $iva = '0', MetodoAmortizacion $m = MetodoAmortizacion::CuotaNivelada): array
{
    $p = mf_parametros('10000', '0.12', $m, Frecuencia::Mensual, 12, iva: $iva);

    return [$p, mf_generar($p)];
}

function mf_prepago(string $fecha, string $abono, TipoRecalculoPrepago $tipo, MetodoAmortizacion $m = MetodoAmortizacion::CuotaNivelada)
{
    [$p, $t] = mf_base('0', $m);

    return (new CalculadoraPrepago)->recalcular(new SolicitudPrepago($p, $t, 3, $fecha, $abono, $tipo));
}

/** Verifica continuidad y cierre de las cuotas recalculadas. */
function mf_invariantes_prepago($r): void
{
    $saldo = $r->saldoNuevo;
    $suma = BigDecimal::zero();
    foreach ($r->cuotas as $c) {
        expect((string) $c->saldoInicial)->toBe((string) $saldo);
        $saldo = $c->saldoFinal;
        $suma = $suma->plus($c->capital);
    }
    expect($saldo->isZero())->toBeTrue();
    expect($suma->isEqualTo($r->saldoNuevo))->toBeTrue();
}

it('abono al inicio del periodo con reducción de cuota', function () {
    // Saldo 7610.80 − 2000 = 5610.80 en 9 periodos al 1 %: 5610.80 × 0.01 / (1 − 1.01^−9) = 655.0127… → 655.01
    $r = mf_prepago('2026-04-30', '2000', TipoRecalculoPrepago::ReduccionCuota);

    expect((string) $r->saldoAnterior)->toBe('7610.80');
    expect((string) $r->saldoNuevo)->toBe('5610.80');
    expect((string) $r->interesAlAbono)->toBe('0.00');
    expect((string) $r->cuotaNivelada)->toBe('655.01');
    expect(count($r->cuotas))->toBe(9);
    expect($r->cuotas[0]->numero)->toBe(4);
    expect(array_map(fn ($c) => (string) $c->interes, $r->cuotas))->toBe(['56.11', '50.12', '44.07', '37.96', '31.79', '25.56', '19.26', '12.91', '6.49']);
    expect((string) $r->cuotas[8]->total)->toBe('654.99');
    expect($r->cuotasEliminadas)->toBe(0);
    mf_invariantes_prepago($r);
});

it('abono al inicio del periodo con reducción de plazo', function () {
    // Se conserva la cuota 888.49: el saldo 5610.80 se agota en 7 cuotas; última 489.98 + 4.90 = 494.88
    $r = mf_prepago('2026-04-30', '2000', TipoRecalculoPrepago::ReduccionPlazo);

    expect(count($r->cuotas))->toBe(7);
    expect($r->cuotasEliminadas)->toBe(2);
    expect(array_map(fn ($c) => (string) $c->capital, $r->cuotas))->toBe(['832.38', '840.71', '849.11', '857.60', '866.18', '874.84', '489.98']);
    expect(array_map(fn ($c) => (string) $c->total, $r->cuotas))->toBe([...array_fill(0, 6, '888.49'), '494.88']);
    // Cuotas 4..10 (31-may … 30-nov); se eliminan la 11 y la 12.
    expect($r->cuotas[6]->numero)->toBe(10);
    expect($r->cuotas[6]->fechaVencimiento->format('Y-m-d'))->toBe('2026-11-30');
    mf_invariantes_prepago($r);
});

it('abono a mitad de periodo: parte el interés del periodo (reducción de cuota)', function () {
    // 15-may: 15 de 31 días transcurridos. Interés al abono = 7610.80 × 0.01 × 15/31 = 36.8264… → 36.83
    // Primer periodo nuevo: tasa 0.01 × 16/31 sobre 5610.80 = 28.9590… → 28.96 ; interés cuota 4 = 28.96 + 36.83 = 65.79
    $r = mf_prepago('2026-05-15', '2000', TipoRecalculoPrepago::ReduccionCuota);

    expect((string) $r->interesAlAbono)->toBe('36.83');
    expect((string) $r->cuotaNivelada)->toBe('651.87');
    expect((string) $r->cuotas[0]->interes)->toBe('65.79');
    expect((string) $r->cuotas[0]->total)->toBe('688.70');
    expect($r->cuotas[0]->fechaInicio->format('Y-m-d'))->toBe('2026-05-15');
    expect((string) $r->cuotas[8]->total)->toBe('651.86');
    mf_invariantes_prepago($r);
});

it('abono a mitad de periodo con reducción de plazo', function () {
    // Capital cuota 4 = 888.49 − 28.96 = 859.53 ; total 859.53 + 65.79 = 925.32 ; 7 cuotas, última 466.05
    $r = mf_prepago('2026-05-15', '2000', TipoRecalculoPrepago::ReduccionPlazo);

    expect((string) $r->cuotas[0]->capital)->toBe('859.53');
    expect((string) $r->cuotas[0]->total)->toBe('925.32');
    expect(count($r->cuotas))->toBe(7);
    expect((string) $r->cuotas[6]->total)->toBe('466.05');
    mf_invariantes_prepago($r);
});

it('capital constante: reducción de cuota y de plazo', function () {
    // 10,000 / 12 = 833.33 ; tras 3 cuotas saldo 10000 − 2499.99 = 7500.01 ; abono 1500.01 → 6000.00
    $cuota = mf_prepago('2026-04-30', '1500.01', TipoRecalculoPrepago::ReduccionCuota, MetodoAmortizacion::CapitalConstante);
    // 6000 / 9 = 666.666… → 666.67 × 8 = 5333.36 ; última 666.64
    expect((string) $cuota->capitalPorPeriodo)->toBe('666.67');
    expect(array_map(fn ($c) => (string) $c->capital, $cuota->cuotas))->toBe([...array_fill(0, 8, '666.67'), '666.64']);
    mf_invariantes_prepago($cuota);

    $plazo = mf_prepago('2026-04-30', '1500.01', TipoRecalculoPrepago::ReduccionPlazo, MetodoAmortizacion::CapitalConstante);
    // Capital 833.33 conservado: 6000 / 833.33 → 7 cuotas de 833.33 (5833.31) y una última de 166.69
    expect(count($plazo->cuotas))->toBe(8);
    expect((string) $plazo->cuotas[7]->capital)->toBe('166.69');
    expect($plazo->cuotasEliminadas)->toBe(1);
    mf_invariantes_prepago($plazo);
});

it('abono por el total del saldo liquida y elimina las cuotas pendientes', function () {
    $r = mf_prepago('2026-05-15', '7610.80', TipoRecalculoPrepago::ReduccionCuota);
    expect($r->cuotas)->toBe([]);
    expect($r->saldoNuevo->isZero())->toBeTrue();
    expect($r->cuotasEliminadas)->toBe(9);
    expect((string) $r->interesAlAbono)->toBe('36.83');
});

it('falla cerrado en casos no soportados', function () {
    expect(fn () => mf_prepago('2026-05-31', '100', TipoRecalculoPrepago::ReduccionCuota))->toThrow(ExcepcionMotorFinanciero::class); // fuera del periodo
    expect(fn () => mf_prepago('2026-04-29', '100', TipoRecalculoPrepago::ReduccionCuota))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_prepago('2026-05-15', '7610.81', TipoRecalculoPrepago::ReduccionCuota))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_prepago('2026-05-15', '100', TipoRecalculoPrepago::ReduccionCuota, MetodoAmortizacion::InteresGlobal))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_prepago('2026-05-15', '100', TipoRecalculoPrepago::ReduccionPlazo, MetodoAmortizacion::AlVencimiento))->toThrow(ExcepcionMotorFinanciero::class);

    $p = mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, gracia: new PeriodoGracia(4));
    expect(fn () => (new CalculadoraPrepago)->recalcular(new SolicitudPrepago($p, mf_generar($p), 3, '2026-05-15', '100', TipoRecalculoPrepago::ReduccionCuota)))
        ->toThrow(ExcepcionMotorFinanciero::class);
});

it('pago al vencimiento con abono parcial reduce el interés de los periodos restantes', function () {
    // 10,000 bullet al 12 %: abono 4,000 al inicio del periodo 4 → interés 6000 × 0.01 = 60.00, última 6060.00
    $r = mf_prepago('2026-04-30', '4000', TipoRecalculoPrepago::ReduccionCuota, MetodoAmortizacion::AlVencimiento);
    expect(array_map(fn ($c) => (string) $c->interes, $r->cuotas))->toBe(array_fill(0, 9, '60.00'));
    expect((string) $r->cuotas[8]->total)->toBe('6060.00');
});

it('cotiza liquidación anticipada sin vencidos con penalización', function () {
    // 15-may: devengado 7610.80 × 0.01 × 15/31 = 36.8264… → 36.83 ; IVA 5.8928 → 5.89
    // Penalización 2 % del saldo vigente: 152.216 → 152.22 ; IVA 24.3552 → 24.36
    // Total = 7610.80 + 36.83 + 5.89 + 152.22 + 24.36 = 7830.10
    [, $t] = mf_base('0.16');
    $pen = new ConceptoConfigurado('liquidacion_anticipada', TipoConcepto::Comision, BaseCalculoConcepto::PorcentajeSaldoInsoluto, '0.02');
    $s = new SolicitudLiquidacion('2026-05-15', $t->cuota(4), [], '0.12', ConvencionDias::Periodica, Frecuencia::Mensual, '0.16', penalizaciones: [$pen]);
    $c = (new CotizadorLiquidacion)->cotizar($s);

    expect((string) $c->capitalVigente)->toBe('7610.80');
    expect((string) $c->interesDevengado)->toBe('36.83');
    expect((string) $c->ivaInteresDevengado)->toBe('5.89');
    expect((string) $c->penalizaciones[0]->monto)->toBe('152.22');
    expect((string) $c->penalizaciones[0]->iva)->toBe('24.36');
    expect((string) $c->total)->toBe('7830.10');
});

it('cotiza liquidación cobrando el interés completo del periodo si el producto lo indica', function () {
    // Interés cuota 4 = 76.11 ; IVA 12.1776 → 12.18 ; total 7610.80 + 76.11 + 12.18 = 7699.09
    [, $t] = mf_base('0.16');
    $s = new SolicitudLiquidacion('2026-05-15', $t->cuota(4), [], '0.12', ConvencionDias::Periodica, Frecuencia::Mensual, '0.16', interesCompletoPeriodo: true);
    expect((string) (new CotizadorLiquidacion)->cotizar($s)->total)->toBe('7699.09');
});

it('cotiza liquidación con cuota vencida y moratorio', function () {
    // Cuotas 1–2 pagadas; cuota 3 (vence 30-abr) impaga: 804.34 + 84.15 + IVA 13.46 = 901.95
    // Al 10-may, cuota 4 en curso: devengado 7610.80 × 0.01 × 10/31 = 24.5509… → 24.55 ; IVA 3.928 → 3.93
    // Moratorio 72 % Real360 sobre 804.34, 10 días: 804.34 × 0.02 = 16.0868 → 16.09 ; IVA 2.5744 → 2.57
    // Total = 7610.80 + 24.55 + 3.93 + 901.95 + 16.09 + 2.57 = 8559.89
    [, $t] = mf_base('0.16');
    $vencida = AdeudoCuota::desdeCuota($t->cuota(3));
    $mor = new ParametrosMoratorio(tasaAnual: '0.72', tasaIva: '0.16');
    $s = new SolicitudLiquidacion('2026-05-10', $t->cuota(4), [$vencida], '0.12', ConvencionDias::Periodica, Frecuencia::Mensual, '0.16', moratorio: $mor);
    $c = (new CotizadorLiquidacion)->cotizar($s);

    expect((string) $c->vencidos)->toBe('901.95');
    expect((string) $c->interesDevengado)->toBe('24.55');
    expect((string) $c->moratorio->interes)->toBe('16.09');
    expect((string) $c->moratorio->iva)->toBe('2.57');
    expect((string) $c->total)->toBe('8559.89');
});

it('rechaza fechas inconsistentes en la cotización', function () {
    [, $t] = mf_base();
    expect(fn () => (new CotizadorLiquidacion)->cotizar(new SolicitudLiquidacion('2026-06-15', $t->cuota(4), [], '0.12', ConvencionDias::Periodica, Frecuencia::Mensual)))
        ->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => (new CotizadorLiquidacion)->cotizar(new SolicitudLiquidacion('2026-05-10', $t->cuota(4), [AdeudoCuota::desdeCuota($t->cuota(5))], '0.12', ConvencionDias::Periodica, Frecuencia::Mensual)))
        ->toThrow(ExcepcionMotorFinanciero::class);
});
