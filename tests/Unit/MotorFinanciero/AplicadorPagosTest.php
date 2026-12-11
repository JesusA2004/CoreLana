<?php

use App\Dominios\MotorFinanciero\Datos\AdeudoConcepto;
use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionPrelacion;
use App\Dominios\MotorFinanciero\Enums\EstrategiaPrelacion;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto as T;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\AplicadorPagos;
use Brick\Math\BigDecimal;

/*
 * Adeudos de prueba:
 *  C1 (vence 28-feb): IVA mor 1.60, mor 10.00, IVA com 8.00, com 50.00, IVA int 16.00, int 100.00, capital 788.49 = 974.09
 *  C2 (vence 31-mar): IVA int 14.74, int 92.12, capital 796.37 = 903.23
 *  Total adeudado = 1877.32
 */
function mf_adeudos_prelacion(): array
{
    return [
        new AdeudoCuota(2, '2026-03-31', [
            new AdeudoConcepto(T::Capital, '796.37'),
            new AdeudoConcepto(T::InteresOrdinario, '92.12'),
            new AdeudoConcepto(T::IvaInteresOrdinario, '14.74'),
        ]),
        new AdeudoCuota(1, '2026-02-28', [
            new AdeudoConcepto(T::Capital, '788.49'),
            new AdeudoConcepto(T::InteresOrdinario, '100.00'),
            new AdeudoConcepto(T::IvaInteresOrdinario, '16.00'),
            new AdeudoConcepto(T::Comision, '50.00', 'cobranza'),
            new AdeudoConcepto(T::IvaComision, '8.00', 'iva_cobranza'),
            new AdeudoConcepto(T::InteresMoratorio, '10.00'),
            new AdeudoConcepto(T::IvaInteresMoratorio, '1.60'),
        ]),
    ];
}

function mf_plano($r): array
{
    return array_map(fn ($a) => $a->numeroCuota.':'.$a->tipo->value.':'.$a->monto, $r->aplicaciones);
}

it('aplica por cuota (más antigua primero) con pago parcial', function () {
    // 500: C1 → 1.60 + 10 + 8 + 50 + 16 + 100 = 185.60 ; capital C1 = 500 − 185.60 = 314.40
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '500', new ConfiguracionPrelacion(EstrategiaPrelacion::PorCuota));

    expect(mf_plano($r))->toBe([
        '1:iva_interes_moratorio:1.60',
        '1:interes_moratorio:10.00',
        '1:iva_comision:8.00',
        '1:comision:50.00',
        '1:iva_interes_ordinario:16.00',
        '1:interes_ordinario:100.00',
        '1:capital:314.40',
    ]);
    expect((string) $r->excedente)->toBe('0.00');
    expect((string) $r->totalAplicado)->toBe('500.00');
    expect((string) $r->aplicaciones[6]->pendienteDespues)->toBe('474.09'); // 788.49 − 314.40
});

it('aplica por concepto a través de cuotas con pago parcial', function () {
    // 500: IVA mor 1.60, mor 10, IVA com 8, com 50 (69.60) ; IVA int C1 16 + C2 14.74 (100.34) ;
    // int C1 100 + C2 92.12 (292.46) ; capital C1 = 500 − 292.46 = 207.54
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '500', new ConfiguracionPrelacion(EstrategiaPrelacion::PorConcepto));

    expect(mf_plano($r))->toBe([
        '1:iva_interes_moratorio:1.60',
        '1:interes_moratorio:10.00',
        '1:iva_comision:8.00',
        '1:comision:50.00',
        '1:iva_interes_ordinario:16.00',
        '2:iva_interes_ordinario:14.74',
        '1:interes_ordinario:100.00',
        '2:interes_ordinario:92.12',
        '1:capital:207.54',
    ]);
    expect((string) $r->aplicadoA(T::Capital))->toBe('207.54');
    expect((string) $r->aplicadoA(T::InteresOrdinario, 2))->toBe('92.12');
});

it('pago exacto liquida todo sin excedente', function (EstrategiaPrelacion $e) {
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '1877.32', new ConfiguracionPrelacion($e));
    expect((string) $r->totalAplicado)->toBe('1877.32');
    expect((string) $r->excedente)->toBe('0.00');
    foreach ($r->aplicaciones as $a) {
        expect($a->pendienteDespues->isZero())->toBeTrue();
    }
})->with([EstrategiaPrelacion::PorCuota, EstrategiaPrelacion::PorConcepto]);

it('sobrepago deja excedente exacto y nunca aplica de más', function () {
    // 2000 − 1877.32 = 122.68
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '2000', new ConfiguracionPrelacion);
    expect((string) $r->excedente)->toBe('122.68');
    expect((string) $r->totalAplicado)->toBe('1877.32');
    expect((string) $r->aplicadoA(T::Capital, 1))->toBe('788.49');
});

it('pago de un centavo y pago cero', function () {
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '0.01', new ConfiguracionPrelacion);
    expect(mf_plano($r))->toBe(['1:iva_interes_moratorio:0.01']);
    $cero = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '0', new ConfiguracionPrelacion);
    expect($cero->aplicaciones)->toBe([]);
    expect((string) $cero->excedente)->toBe('0.00');
});

it('respeta un orden configurado distinto (capital primero)', function () {
    $orden = [T::Capital, T::InteresOrdinario, T::IvaInteresOrdinario, T::Comision, T::IvaComision, T::InteresMoratorio, T::IvaInteresMoratorio];
    $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '800', new ConfiguracionPrelacion(EstrategiaPrelacion::PorCuota, $orden));
    // 788.49 a capital C1 y 11.51 a interés C1
    expect(mf_plano($r))->toBe(['1:capital:788.49', '1:interes_ordinario:11.51']);
});

it('falla si un concepto adeudado no está en la prelación o el pago es inválido', function () {
    $orden = [T::Capital, T::InteresOrdinario, T::IvaInteresOrdinario];
    expect(fn () => (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '10', new ConfiguracionPrelacion(EstrategiaPrelacion::PorCuota, $orden)))
        ->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '-1', new ConfiguracionPrelacion))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), '1.001', new ConfiguracionPrelacion))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ConfiguracionPrelacion(EstrategiaPrelacion::PorCuota, [T::Capital, T::Capital]))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new AdeudoConcepto(T::Capital, '-1'))->toThrow(ExcepcionMotorFinanciero::class);
});

it('conserva la suma exacta en pagos aleatorios deterministas', function () {
    mt_srand(20260101);
    $total = BigDecimal::of('1877.32');
    for ($i = 0; $i < 300; $i++) {
        $pago = BigDecimal::ofUnscaledValue(mt_rand(0, 250000), 2);
        foreach ([EstrategiaPrelacion::PorCuota, EstrategiaPrelacion::PorConcepto] as $e) {
            $r = (new AplicadorPagos)->aplicar(mf_adeudos_prelacion(), $pago, new ConfiguracionPrelacion($e));
            $suma = BigDecimal::zero();
            foreach ($r->aplicaciones as $a) {
                expect($a->monto->isPositive())->toBeTrue();
                $suma = $suma->plus($a->monto);
            }
            expect($suma->plus($r->excedente)->isEqualTo($pago))->toBeTrue();
            expect((string) $r->totalAplicado)->toBe((string) $suma->toScale(2));
            expect($r->excedente->isEqualTo(BigDecimal::max($pago->minus($total), BigDecimal::zero())))->toBeTrue();
        }
    }
});
