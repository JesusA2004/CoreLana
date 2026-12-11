<?php

use App\Dominios\MotorFinanciero\Datos\AdeudoConcepto;
use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraMoratorio;

function mf_adeudos_vencidos(): array
{
    return [
        new AdeudoCuota(1, '2026-02-28', [
            new AdeudoConcepto(TipoConcepto::Capital, '788.49'),
            new AdeudoConcepto(TipoConcepto::InteresOrdinario, '100.00'),
            new AdeudoConcepto(TipoConcepto::IvaInteresOrdinario, '16.00'),
            new AdeudoConcepto(TipoConcepto::Comision, '50.00', 'cobranza'),
            new AdeudoConcepto(TipoConcepto::IvaComision, '8.00', 'iva_cobranza'),
        ]),
        new AdeudoCuota(2, '2026-03-31', [
            new AdeudoConcepto(TipoConcepto::Capital, '796.37'),
            new AdeudoConcepto(TipoConcepto::InteresOrdinario, '92.12'),
            new AdeudoConcepto(TipoConcepto::IvaInteresOrdinario, '14.74'),
        ]),
        new AdeudoCuota(3, '2026-04-30', [new AdeudoConcepto(TipoConcepto::Capital, '804.34')]),
    ];
}

it('calcula moratorio diario sobre capital vencido con IVA', function () {
    // Tasa 72 % anual Real360. A 10-abr-2026:
    //  cuota 1: 28-feb → 10-abr = 41 días: 788.49 × 0.72 × 41/360 = 788.49 × 0.082 = 64.65618 → 64.66 ; IVA 10.3456 → 10.35
    //  cuota 2: 31-mar → 10-abr = 10 días: 796.37 × 0.02 = 15.9274 → 15.93 ; IVA 2.5488 → 2.55
    //  cuota 3 aún no vence → sin moratorio
    $p = new ParametrosMoratorio(tasaAnual: '0.72', convencion: ConvencionDias::Real360, tasaIva: '0.16');
    $r = (new CalculadoraMoratorio)->calcular(mf_adeudos_vencidos(), $p, '2026-01-01', '2026-04-10');

    expect(count($r->detalle))->toBe(2);
    expect($r->detalle[0]->dias)->toBe(41);
    expect((string) $r->detalle[0]->interes)->toBe('64.66');
    expect((string) $r->detalle[0]->iva)->toBe('10.35');
    expect((string) $r->detalle[1]->interes)->toBe('15.93');
    expect((string) $r->detalle[1]->iva)->toBe('2.55');
    expect((string) $r->interes)->toBe('80.59');
    expect((string) $r->iva)->toBe('12.90');
    expect((string) $r->total())->toBe('93.49');
});

it('acepta la tasa como factor sobre la ordinaria', function () {
    // 2 × 0.36 = 0.72 → mismos resultados
    $p = new ParametrosMoratorio(factorSobreOrdinaria: '2', tasaOrdinariaAnual: '0.36', tasaIva: '0.16');
    $r = (new CalculadoraMoratorio)->calcular(mf_adeudos_vencidos(), $p, '2026-01-01', '2026-04-10');
    expect((string) $r->interes)->toBe('80.59');
});

it('usa como base la cuota vencida sin IVA cuando se configura', function () {
    // Base cuota 1 = 788.49 + 100.00 + 50.00 = 938.49 (excluye IVA) ; 938.49 × 0.082 = 76.95618 → 76.96
    $p = new ParametrosMoratorio(tasaAnual: '0.72', base: BaseMoratorio::CuotaVencida, causaIva: false);
    $r = (new CalculadoraMoratorio)->calcular(mf_adeudos_vencidos(), $p, '2026-01-01', '2026-04-10');
    expect((string) $r->detalle[0]->base)->toBe('938.49');
    expect((string) $r->detalle[0]->interes)->toBe('76.96');
    expect($r->iva->isZero())->toBeTrue();
});

it('calcula solo el rango solicitado (desde exclusivo, hasta inclusivo)', function () {
    // Desde 1-abr: cuota 1 → 9 días: 788.49 × 0.018 = 14.19282 → 14.19 ; cuota 2 → 9 días: 796.37 × 0.018 = 14.33466 → 14.33
    $p = new ParametrosMoratorio(tasaAnual: '0.72', causaIva: false);
    $r = (new CalculadoraMoratorio)->calcular(mf_adeudos_vencidos(), $p, '2026-04-01', '2026-04-10');
    expect(array_map(fn ($d) => (string) $d->interes, $r->detalle))->toBe(['14.19', '14.33']);
    expect(array_map(fn ($d) => $d->dias, $r->detalle))->toBe([9, 9]);
});

it('no genera moratorio el mismo día del vencimiento', function () {
    $p = new ParametrosMoratorio(tasaAnual: '0.72');
    $r = (new CalculadoraMoratorio)->calcular(mf_adeudos_vencidos(), $p, '2026-01-01', '2026-02-28');
    expect($r->detalle)->toBe([]);
    expect($r->total()->isZero())->toBeTrue();
});

it('capitaliza diariamente solo si se configura', function () {
    // Base 1000, 36 % Real360 = 0.001 diario, 10 días: simple 10.00 ; compuesto 1000 × (1.001^10 − 1) = 10.0451…→ 10.05
    $a = [new AdeudoCuota(1, '2026-01-01', [new AdeudoConcepto(TipoConcepto::Capital, '1000')])];
    $simple = (new CalculadoraMoratorio)->calcular($a, new ParametrosMoratorio(tasaAnual: '0.36', causaIva: false), '2026-01-01', '2026-01-11');
    $compuesto = (new CalculadoraMoratorio)->calcular($a, new ParametrosMoratorio(tasaAnual: '0.36', causaIva: false, capitalizable: true), '2026-01-01', '2026-01-11');
    expect((string) $simple->interes)->toBe('10.00');
    expect((string) $compuesto->interes)->toBe('10.05');
});

it('respeta año bisiesto con Real365 y RealReal', function () {
    // 1-feb-2028 → 1-mar-2028 = 29 días: 1000 × 0.365 × 29/365 = 29.00 ; 1000 × 0.366 × 29/366 = 29.00
    $a = [new AdeudoCuota(1, '2028-02-01', [new AdeudoConcepto(TipoConcepto::Capital, '1000')])];
    $r365 = (new CalculadoraMoratorio)->calcular($a, new ParametrosMoratorio(tasaAnual: '0.365', convencion: ConvencionDias::Real365, causaIva: false), '2028-01-01', '2028-03-01');
    $rr = (new CalculadoraMoratorio)->calcular($a, new ParametrosMoratorio(tasaAnual: '0.366', convencion: ConvencionDias::RealReal, causaIva: false), '2028-01-01', '2028-03-01');
    expect((string) $r365->interes)->toBe('29.00');
    expect((string) $rr->interes)->toBe('29.00');
});

it('valida la configuración', function () {
    expect(fn () => new ParametrosMoratorio)->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ParametrosMoratorio(tasaAnual: '0.5', factorSobreOrdinaria: '2', tasaOrdinariaAnual: '0.3'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ParametrosMoratorio(factorSobreOrdinaria: '2'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => (new CalculadoraMoratorio)->calcular([], new ParametrosMoratorio(tasaAnual: '0.5'), '2026-02-01', '2026-01-01'))->toThrow(ExcepcionMotorFinanciero::class);
});
