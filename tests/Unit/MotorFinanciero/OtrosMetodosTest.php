<?php

require_once __DIR__.'/Ayudantes.php';

use App\Dominios\MotorFinanciero\Datos\ConfiguracionRedondeo;
use App\Dominios\MotorFinanciero\Datos\Redondeo;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use Brick\Math\RoundingMode;

/*
 * Capital constante, interés global y pago al vencimiento. Esperados calculados a mano
 * (aritmética explícita en cada comentario).
 */

it('capital constante mensual con IVA', function () {
    // 12,000 al 24 % anual (2 % mensual), 12 meses: capital 1000; interés = saldo × 0.02.
    $t = mf_generar(mf_parametros('12000', '0.24', MetodoAmortizacion::CapitalConstante, Frecuencia::Mensual, 12, iva: '0.16'));

    expect((string) $t->capitalPorPeriodo)->toBe('1000.00');
    expect(mf_columna($t, 'capital'))->toBe(array_fill(0, 12, '1000.00'));
    expect(mf_columna($t, 'interes'))->toBe(['240.00', '220.00', '200.00', '180.00', '160.00', '140.00', '120.00', '100.00', '80.00', '60.00', '40.00', '20.00']);
    // IVA = interés × 0.16: 38.40, 35.20, …, 3.20
    expect(mf_columna($t, 'ivaInteres'))->toBe(['38.40', '35.20', '32.00', '28.80', '25.60', '22.40', '19.20', '16.00', '12.80', '9.60', '6.40', '3.20']);
    expect((string) $t->cuotas[0]->total)->toBe('1278.40'); // 1000 + 240 + 38.40
    expect((string) $t->totales->interes)->toBe('1560.00'); // 0.02 × 1000 × (12+11+…+1) = 20 × 78
    expect((string) $t->totales->ivaInteres)->toBe('249.60'); // 1560 × 0.16
    mf_invariantes($t);
});

it('capital constante semanal: la última cuota absorbe el redondeo del capital', function () {
    // 3,000 / 7 = 428.571… → 428.57 × 6 = 2571.42 ; última 3000 − 2571.42 = 428.58
    // Interés 1 % sobre saldo: 30.00, 2571.43→25.71, 2142.86→21.43, 1714.29→17.14, 1285.72→12.86, 857.15→8.57, 428.58→4.29
    $t = mf_generar(mf_parametros('3000', '0.52', MetodoAmortizacion::CapitalConstante, Frecuencia::Semanal, 7, '2026-01-05'));

    expect(mf_columna($t, 'capital'))->toBe([...array_fill(0, 6, '428.57'), '428.58']);
    expect(mf_columna($t, 'interes'))->toBe(['30.00', '25.71', '21.43', '17.14', '12.86', '8.57', '4.29']);
    mf_invariantes($t);
});

it('interés global semanal (microcrédito): interés total sobre monto original repartido en partes iguales', function () {
    // 10,000 a 104 % anual, 16 semanas, Periodica: interés total = 10000 × 1.04 × 16/52 = 3200.00
    // Interés por cuota 3200/16 = 200.00 ; capital 10000/16 = 625.00 ; IVA 200 × 0.16 = 32.00 ; total 857.00
    $t = mf_generar(mf_parametros('10000', '1.04', MetodoAmortizacion::InteresGlobal, Frecuencia::Semanal, 16, '2026-01-05', iva: '0.16'));

    expect(mf_columna($t, 'interes'))->toBe(array_fill(0, 16, '200.00'));
    expect(mf_columna($t, 'capital'))->toBe(array_fill(0, 16, '625.00'));
    expect(mf_columna($t, 'total'))->toBe(array_fill(0, 16, '857.00'));
    expect((string) $t->totales->interes)->toBe('3200.00');
    mf_invariantes($t);
});

it('interés global: la última cuota absorbe diferencias de interés y capital', function () {
    // 10,000 a 60 % anual, 13 semanas: total = 10000 × 0.6 × 13/52 = 1500.00
    // 1500/13 = 115.3846… → 115.38 × 12 = 1384.56 ; última 115.44
    // 10000/13 = 769.2307… → 769.23 × 12 = 9230.76 ; última 769.24
    $t = mf_generar(mf_parametros('10000', '0.6', MetodoAmortizacion::InteresGlobal, Frecuencia::Semanal, 13, '2026-01-05'));

    expect(mf_columna($t, 'interes'))->toBe([...array_fill(0, 12, '115.38'), '115.44']);
    expect(mf_columna($t, 'capital'))->toBe([...array_fill(0, 12, '769.23'), '769.24']);
    expect((string) $t->totales->interes)->toBe('1500.00');
    mf_invariantes($t);
});

it('interés global con días reales usa los días totales del plazo', function () {
    // 31-ene → 28-feb → 31-mar → 30-abr: 28 + 31 + 30 = 89 días; 10000 × 0.36 × 89/360 = 890.00
    // 890 / 3 = 296.666… → 296.67 × 2 = 593.34 ; última 296.66
    $t = mf_generar(mf_parametros('10000', '0.36', MetodoAmortizacion::InteresGlobal, Frecuencia::Mensual, 3, convencion: ConvencionDias::Real360));

    expect(mf_columna($t, 'interes'))->toBe(['296.67', '296.67', '296.66']);
    expect(mf_columna($t, 'capital'))->toBe(['3333.33', '3333.33', '3333.34']);
    mf_invariantes($t);
});

it('interés global falla si el redondeo hacia arriba dejaría negativa la última cuota', function () {
    // Interés total 1.00 en 3 cuotas con redondeo Up al peso: 1/3 → 1.00 × 2 = 2.00 > 1.00
    mf_generar(mf_parametros('100', '0.04', MetodoAmortizacion::InteresGlobal, Frecuencia::Mensual, 3,
        redondeo: new ConfiguracionRedondeo(interes: new Redondeo(0, RoundingMode::Up))));
})->throws(ExcepcionMotorFinanciero::class);

it('pago al vencimiento: interés periódico y capital en la última cuota', function () {
    // 50,000 al 18 % anual, mensual Periodica: interés 50000 × 0.015 = 750.00 cada mes; última 50,750.00
    $t = mf_generar(mf_parametros('50000', '0.18', MetodoAmortizacion::AlVencimiento, Frecuencia::Mensual, 6));

    expect(mf_columna($t, 'capital'))->toBe([...array_fill(0, 5, '0.00'), '50000.00']);
    expect(mf_columna($t, 'interes'))->toBe(array_fill(0, 6, '750.00'));
    expect((string) $t->cuotas[5]->total)->toBe('50750.00');
    mf_invariantes($t);
});

it('pago al vencimiento con Real365', function () {
    // 50000 × 0.18 × 28/365 = 690.4109… → 690.41 ; × 31/365 = 764.3835… → 764.38 ; × 30/365 = 739.7260… → 739.73
    $t = mf_generar(mf_parametros('50000', '0.18', MetodoAmortizacion::AlVencimiento, Frecuencia::Mensual, 3, convencion: ConvencionDias::Real365));
    expect(mf_columna($t, 'interes'))->toBe(['690.41', '764.38', '739.73']);
    mf_invariantes($t);
});

it('pago al vencimiento con 30E/360', function () {
    // 31-ene→28-feb = 28 días 30E ; 28-feb→31-mar = 32 ; 31-mar→30-abr = 30
    // 10000 × 0.36/360 = 10 por día → 280.00, 320.00, 300.00
    $t = mf_generar(mf_parametros('10000', '0.36', MetodoAmortizacion::AlVencimiento, Frecuencia::Mensual, 3, convencion: ConvencionDias::Treinta360));
    expect(mf_columna($t, 'dias'))->toBe(['28', '32', '30']);
    expect(mf_columna($t, 'interes'))->toBe(['280.00', '320.00', '300.00']);
});

it('pago único (plazo 1) es un crédito simple', function () {
    // 1000 al 36 % Real360, 31-ene → 2-mar = 30 días: 1000 × 0.36 × 30/360 = 30.00
    $t = mf_generar(mf_parametros('1000', '0.36', MetodoAmortizacion::AlVencimiento, Frecuencia::Mensual, 1, primerPago: '2026-03-02', convencion: ConvencionDias::Real360));
    expect((string) $t->cuotas[0]->interes)->toBe('30.00');
    expect((string) $t->cuotas[0]->total)->toBe('1030.00');
});

it('rechaza entradas inválidas', function () {
    expect(fn () => mf_parametros('0', '0.1', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_parametros('100.001', '0.1', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_parametros('100', '0.1234567890123', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_parametros('100', '-0.1', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_generar(mf_parametros('100', '0.1', MetodoAmortizacion::CapitalConstante, Frecuencia::Mensual, 3, cuotaIncluyeIva: true)))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new Redondeo(3))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new Redondeo(2, RoundingMode::Unnecessary))->toThrow(ExcepcionMotorFinanciero::class);
});
