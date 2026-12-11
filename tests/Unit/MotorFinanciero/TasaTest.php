<?php

use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraTasa;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use Brick\Math\BigDecimal;

function mf_tasa(string $anual, ConvencionDias $c, Frecuencia $f, string $ini, string $fin, ?string $fraccion = null): string
{
    return (string) CalculadoraTasa::tasaPeriodo(BigDecimal::of($anual), $c, $f, Fechas::de($ini), Fechas::de($fin), $fraccion === null ? null : BigDecimal::of($fraccion));
}

it('convierte tasa anual a periódica por número de periodos', function () {
    // 0.12 / 12 = 0.01 ; 0.52 / 52 = 0.01 ; 0.48 / 24 = 0.02 ; 0.12 / 12 × 0.5 = 0.005
    expect(mf_tasa('0.12', ConvencionDias::Periodica, Frecuencia::Mensual, '2026-01-31', '2026-02-28'))->toBe('0.01000000000000000000');
    expect(mf_tasa('0.52', ConvencionDias::Periodica, Frecuencia::Semanal, '2026-01-05', '2026-01-12'))->toBe('0.01000000000000000000');
    expect(mf_tasa('0.48', ConvencionDias::Periodica, Frecuencia::Quincenal, '2026-01-05', '2026-01-15'))->toBe('0.02000000000000000000');
    expect(mf_tasa('0.12', ConvencionDias::Periodica, Frecuencia::Mensual, '2026-01-31', '2026-02-28', '0.5'))->toBe('0.00500000000000000000');
});

it('usa días reales entre fechas con Real360 y Real365', function () {
    // 0.36 × 28 / 360 = 0.028 ; 0.365 × 31 / 365 = 0.031 ; 0.1 × 31 / 365 = 0.00849315068493150684931… → HalfEven 20
    expect(mf_tasa('0.36', ConvencionDias::Real360, Frecuencia::Mensual, '2026-01-31', '2026-02-28'))->toBe('0.02800000000000000000');
    expect(mf_tasa('0.365', ConvencionDias::Real365, Frecuencia::Mensual, '2026-01-01', '2026-02-01'))->toBe('0.03100000000000000000');
    expect(mf_tasa('0.1', ConvencionDias::Real365, Frecuencia::Mensual, '2026-01-01', '2026-02-01'))->toBe('0.00849315068493150685');
});

it('cuenta el febrero bisiesto', function () {
    // 2028-02-01 → 2028-03-01 = 29 días. Real360: 0.36 × 29/360 = 0.029 ; Real365 0.365 × 29/365 = 0.029
    expect(mf_tasa('0.36', ConvencionDias::Real360, Frecuencia::Mensual, '2028-02-01', '2028-03-01'))->toBe('0.02900000000000000000');
    expect(mf_tasa('0.365', ConvencionDias::Real365, Frecuencia::Mensual, '2028-02-01', '2028-03-01'))->toBe('0.02900000000000000000');
    // RealReal: 0.12 × 29/366 = 0.00950819672131147540983… → 0.00950819672131147541
    expect(mf_tasa('0.12', ConvencionDias::RealReal, Frecuencia::Mensual, '2028-02-01', '2028-03-01'))->toBe('0.00950819672131147541');
});

it('parte el periodo por año calendario con RealReal (Actual/Actual ISDA)', function () {
    // 17-dic-2027 → 16-ene-2028: 15 días de 2027 (/365) + 15 días de 2028 (/366)
    // = 0.0410958904109589041… + 0.0409836065573770491… = 0.08207949696833595329 (20 dec.)
    expect(mf_tasa('1', ConvencionDias::RealReal, Frecuencia::Mensual, '2027-12-17', '2028-01-16'))->toBe('0.08207949696833595329');
});

it('usa 30E/360 con Treinta360', function () {
    // 31-ene → 28-feb = 28 días 30E → 0.36 × 28/360 = 0.028 ; 28-feb → 31-mar = 32 → 0.032
    expect(mf_tasa('0.36', ConvencionDias::Treinta360, Frecuencia::Mensual, '2026-01-31', '2026-02-28'))->toBe('0.02800000000000000000');
    expect(mf_tasa('0.36', ConvencionDias::Treinta360, Frecuencia::Mensual, '2026-02-28', '2026-03-31'))->toBe('0.03200000000000000000');
});

it('rechaza tasa negativa y periodos invertidos', function () {
    expect(fn () => mf_tasa('-0.1', ConvencionDias::Real360, Frecuencia::Mensual, '2026-01-01', '2026-02-01'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_tasa('0.1', ConvencionDias::Real360, Frecuencia::Mensual, '2026-02-01', '2026-01-01'))->toThrow(ExcepcionMotorFinanciero::class);
});
