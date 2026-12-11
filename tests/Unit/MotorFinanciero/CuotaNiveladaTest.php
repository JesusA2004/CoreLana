<?php

require_once __DIR__.'/Ayudantes.php';

use App\Dominios\MotorFinanciero\Datos\ConfiguracionRedondeo;
use App\Dominios\MotorFinanciero\Datos\Redondeo;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/*
 * Valores esperados: fórmula de anualidad calculada a mano para la cuota y, para las tablas
 * completas, con la implementación de referencia independiente en racionales exactos
 * (tests/Unit/MotorFinanciero/referencia/referencia_independiente.py), que no comparte código
 * con el motor.
 */

it('reproduce el ejemplo de libro: 10,000 al 12 % anual, 12 meses → cuota 888.49', function () {
    // C = P·r / (1 − (1+r)^−n) = 10000·0.01 / (1 − 1.01^−12) = 100 / 0.112449237… = 888.4878867… → 888.49
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12));

    expect((string) $t->cuotaNivelada)->toBe('888.49');
    expect(mf_columna($t, 'interes'))->toBe(['100.00', '92.12', '84.15', '76.11', '67.98', '59.78', '51.49', '43.12', '34.67', '26.13', '17.51', '8.80']);
    expect(mf_columna($t, 'capital'))->toBe(['788.49', '796.37', '804.34', '812.38', '820.51', '828.71', '837.00', '845.37', '853.82', '862.36', '870.98', '879.67']);
    expect(mf_columna($t, 'saldoFinal'))->toBe(['9211.51', '8415.14', '7610.80', '6798.42', '5977.91', '5149.20', '4312.20', '3466.83', '2613.01', '1750.65', '879.67', '0.00']);
    // La última cuota absorbe el redondeo: 879.67 + 8.80 = 888.47 (2 centavos menos).
    expect(mf_columna($t, 'total'))->toBe([...array_fill(0, 11, '888.49'), '888.47']);
    expect((string) $t->totales->interes)->toBe('661.86'); // 12 × 888.49 − 2 − 10000 = 661.86
    mf_invariantes($t);
});

it('calcula microcrédito semanal con IVA 16 % sobre interés', function () {
    // 5,000 al 52 % anual semanal (1 % por semana), 16 semanas.
    // C = 50 / (1 − 1.01^−16) = 50 / 0.147178… = 339.7228… → 339.72. IVA cuota 1 = 50 × 0.16 = 8.00.
    $t = mf_generar(mf_parametros('5000', '0.52', MetodoAmortizacion::CuotaNivelada, Frecuencia::Semanal, 16, '2026-01-05', iva: '0.16'));

    expect((string) $t->cuotaNivelada)->toBe('339.72');
    expect(mf_columna($t, 'interes'))->toBe(['50.00', '47.10', '44.18', '41.22', '38.24', '35.22', '32.18', '29.10', '25.99', '22.86', '19.69', '16.49', '13.26', '9.99', '6.69', '3.36']);
    expect(mf_columna($t, 'ivaInteres'))->toBe(['8.00', '7.54', '7.07', '6.60', '6.12', '5.64', '5.15', '4.66', '4.16', '3.66', '3.15', '2.64', '2.12', '1.60', '1.07', '0.54']);
    expect(mf_columna($t, 'total'))->toBe(['347.72', '347.26', '346.79', '346.32', '345.84', '345.36', '344.87', '344.38', '343.88', '343.38', '342.87', '342.36', '341.84', '341.32', '340.79', '340.31']);
    expect(mf_columna($t, 'capital')[15])->toBe('336.41');
    expect($t->cuotas[15]->fechaVencimiento->format('Y-m-d'))->toBe('2026-04-27'); // 5-ene + 16 × 7 días
    mf_invariantes($t);
});

it('trata IVA exento (tasa 0) y bandera de IVA desactivada igual', function () {
    $exento = mf_generar(mf_parametros('5000', '0.52', MetodoAmortizacion::CuotaNivelada, Frecuencia::Semanal, 16, '2026-01-05', iva: '0'));
    $sinBandera = mf_generar(mf_parametros('5000', '0.52', MetodoAmortizacion::CuotaNivelada, Frecuencia::Semanal, 16, '2026-01-05', iva: '0.16', ivaSobreInteres: false));

    expect($exento->totales->ivaInteres->isZero())->toBeTrue();
    expect(mf_columna($sinBandera, 'total'))->toBe(mf_columna($exento, 'total'));
    expect(mf_columna($exento, 'total')[0])->toBe('339.72');
});

it('calcula quincenal (días 15 y fin de mes)', function () {
    // 12,000 al 48 % anual, 2 % quincenal, 6 quincenas. C = 240 / (1 − 1.02^−6) = 240 / 0.1120286… = 2142.31
    $t = mf_generar(mf_parametros('12000', '0.48', MetodoAmortizacion::CuotaNivelada, Frecuencia::Quincenal, 6, '2026-01-05'));

    expect((string) $t->cuotaNivelada)->toBe('2142.31');
    expect(mf_columna($t, 'interes'))->toBe(['240.00', '201.95', '163.15', '123.56', '83.19', '42.01']);
    expect(mf_columna($t, 'capital'))->toBe(['1902.31', '1940.36', '1979.16', '2018.75', '2059.12', '2100.30']);
    expect(array_map(fn ($c) => $c->fechaVencimiento->format('Y-m-d'), $t->cuotas))
        ->toBe(['2026-01-15', '2026-01-31', '2026-02-15', '2026-02-28', '2026-03-15', '2026-03-31']);
    mf_invariantes($t);
});

it('usa días reales (Real360) con anualidad generalizada: la tabla cierra exactamente', function () {
    // 10,000 al 36 % anual, desde 31-ene: días 28, 31, 30, 31, 30, 31 → tasas 0.001 × días.
    // Cuota que anula el saldo con esas tasas: 1844.99 (referencia independiente).
    $t = mf_generar(mf_parametros('10000', '0.36', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 6, convencion: ConvencionDias::Real360));

    expect((string) $t->cuotaNivelada)->toBe('1844.99');
    expect(mf_columna($t, 'dias'))->toBe(['28', '31', '30', '31', '30', '31']);
    // Interés cuota 1 = 10000 × 0.36 × 28/360 = 280.00 ; cuota 2 = 8435.01 × 0.031 = 261.48531 → 261.49
    expect(mf_columna($t, 'interes'))->toBe(['280.00', '261.49', '205.55', '161.57', '105.86', '55.48']);
    expect(mf_columna($t, 'total'))->toBe([...array_fill(0, 5, '1844.99'), '1845.00']);
    mf_invariantes($t);
});

it('nivela la cuota total con IVA incluido', function () {
    // Anualidad a 1 % × 1.16 = 1.16 % mensual: 10000 × 0.0116 / (1 − 1.0116^−12) = 897.49
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, iva: '0.16', cuotaIncluyeIva: true));

    expect((string) $t->cuotaNivelada)->toBe('897.49');
    expect(mf_columna($t, 'total'))->toBe([...array_fill(0, 11, '897.49'), '897.53']);
    // Cuota 1: interés 100.00, IVA 16.00, capital 897.49 − 116.00 = 781.49
    expect((string) $t->cuotas[0]->capital)->toBe('781.49');
    expect(mf_columna($t, 'capital')[11])->toBe('887.24');
    mf_invariantes($t);
});

it('redondea la cuota al peso siguiente según regla de producto y ajusta la última', function () {
    // 888.4878… → 889.00 (escala 0, Up). Última: saldo 873.76 + interés 8.74 = 882.50.
    $red = new ConfiguracionRedondeo(cuota: new Redondeo(0, RoundingMode::Up));
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, redondeo: $red));

    expect((string) $t->cuotaNivelada)->toBe('889.00');
    expect(mf_columna($t, 'saldoFinal')[10])->toBe('873.76');
    expect((string) $t->cuotas[11]->total)->toBe('882.50');
    mf_invariantes($t);
});

it('usa redondeo bancario de interés cuando el producto lo indica', function () {
    // 1,000.50 al 1 % mensual: interés exacto 10.005 → HalfUp 10.01 / HalfEven 10.00
    $comercial = mf_generar(mf_parametros('1000.50', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 2));
    $bancario = mf_generar(mf_parametros('1000.50', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 2,
        redondeo: new ConfiguracionRedondeo(interes: new Redondeo(2, RoundingMode::HalfEven))));

    expect((string) $comercial->cuotas[0]->interes)->toBe('10.01');
    expect((string) $bancario->cuotas[0]->interes)->toBe('10.00');
    mf_invariantes($comercial);
    mf_invariantes($bancario);
});

it('con tasa cero reparte el principal en partes iguales', function () {
    // 1000 / 3 = 333.333… → 333.33, última 333.34
    $t = mf_generar(mf_parametros('1000', '0', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3));
    expect(mf_columna($t, 'capital'))->toBe(['333.33', '333.33', '333.34']);
    expect($t->totales->interes->isZero())->toBeTrue();
    mf_invariantes($t);
});

it('la anualidad generalizada coincide con la fórmula cerrada para tasas iguales', function () {
    // C = S·r/(1−(1+r)^−n), S = 250000, r = 0.015, n = 36: 1.015^36 = 1.7091395381, 1 − 1/1.7091395381 = 0.4149103…,
    // 3750 / 0.4149103 = 9038.0988839… (verificado también con racionales exactos).
    $c = GeneradorTablaAmortizacion::anualidad(BigDecimal::of('250000'), array_fill(0, 36, BigDecimal::of('0.015')));
    expect((string) $c->toScale(2, RoundingMode::HalfUp))->toBe('9038.10');
    expect((string) $c->toScale(7, RoundingMode::HalfUp))->toBe('9038.0988840');
});
