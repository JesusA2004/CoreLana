<?php

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraDevengo;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use Brick\Math\BigDecimal;

/*
 * Devengo diario a escala 12. Esperados: división exacta a mano/decimal de alta precisión
 * redondeada HalfEven a 12 decimales.
 */

it('devenga en línea recta el interés programado y concilia al vencimiento', function () {
    // Interés de la cuota 76.11, periodo 30-abr → 31-may (31 días).
    // Al 15-may: 76.11 × 15/31 = 36.827419354838709… → 36.827419354839 ; día 1: 76.11/31 = 2.455161290323
    $d = new CalculadoraDevengo;
    $parcial = $d->devengarLineal(BigDecimal::of('76.11'), Fechas::de('2026-04-30'), Fechas::de('2026-05-31'), '2026-05-15');

    expect($parcial->dias)->toBe(15);
    expect((string) $parcial->acumulado)->toBe('36.827419354839');
    expect((string) $parcial->diario[0]->monto)->toBe('2.455161290323');
    expect($parcial->diario[0]->fecha->format('Y-m-d'))->toBe('2026-05-01');

    $completo = $d->devengarLineal(BigDecimal::of('76.11'), Fechas::de('2026-04-30'), Fechas::de('2026-05-31'), '2026-06-30');
    expect($completo->dias)->toBe(31); // se topa en el vencimiento
    expect((string) $completo->acumulado)->toBe('76.110000000000');

    $suma = BigDecimal::zero();
    foreach ($completo->diario as $dia) {
        expect($dia->monto->isNegative())->toBeFalse();
        $suma = $suma->plus($dia->monto);
    }
    expect($suma->isEqualTo(BigDecimal::of('76.11')))->toBeTrue();
});

it('devenga sobre saldo con días reales', function () {
    // 10,000 al 36 % Real360: 10000 × 0.36 / 360 = 10.00 diarios ; 10 días = 100.000000000000
    $r = (new CalculadoraDevengo)->devengarSobreSaldo(BigDecimal::of('10000'), BigDecimal::of('0.36'), ConvencionDias::Real360, Frecuencia::Mensual,
        Fechas::de('2026-01-31'), Fechas::de('2026-02-28'), '2026-02-10');
    expect((string) $r->acumulado)->toBe('100.000000000000');
    expect(array_map(fn ($x) => (string) $x->monto, $r->diario))->toBe(array_fill(0, 10, '10.000000000000'));
});

it('devenga sobre saldo con convención periódica por fracción de días', function () {
    // 7,610.80 × 0.01 × 15/31 = 36.826451612903…
    $r = (new CalculadoraDevengo)->devengarSobreSaldo(BigDecimal::of('7610.80'), BigDecimal::of('0.12'), ConvencionDias::Periodica, Frecuencia::Mensual,
        Fechas::de('2026-04-30'), Fechas::de('2026-05-31'), '2026-05-15');
    expect((string) $r->acumulado)->toBe('36.826451612903');
});

it('no devenga antes del inicio del periodo', function () {
    $r = (new CalculadoraDevengo)->devengarLineal(BigDecimal::of('50'), Fechas::de('2026-04-30'), Fechas::de('2026-05-31'), '2026-04-10');
    expect($r->dias)->toBe(0);
    expect($r->acumulado->isZero())->toBeTrue();
    expect($r->diario)->toBe([]);
});
