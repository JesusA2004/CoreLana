<?php

require_once __DIR__.'/Ayudantes.php';

use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\PeriodoGracia;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;

/*
 * Esperados: aritmética a mano en comentarios; cuotas niveladas posteriores a la gracia con la
 * referencia independiente (referencia/referencia_independiente.py, casos "gracia …").
 */

it('gracia de capital: paga solo interés y luego amortiza en los periodos restantes', function () {
    // 12,000 al 24 % (2 % mensual), 6 meses, 2 de gracia de capital.
    // Cuotas 1–2: interés 240.00. Cuotas 3–6: anualidad de 12,000 en 4 periodos = 3151.49
    $t = mf_generar(mf_parametros('12000', '0.24', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 6,
        gracia: new PeriodoGracia(2, TipoGracia::Capital)));

    expect((string) $t->cuotaNivelada)->toBe('3151.49');
    expect(mf_columna($t, 'capital'))->toBe(['0.00', '0.00', '2911.49', '2969.72', '3029.11', '3089.68']);
    expect(mf_columna($t, 'interes'))->toBe(['240.00', '240.00', '240.00', '181.77', '122.38', '61.79']);
    expect(mf_columna($t, 'total'))->toBe(['240.00', '240.00', '3151.49', '3151.49', '3151.49', '3151.47']);
    expect($t->cuotas[0]->esGracia && $t->cuotas[1]->esGracia && ! $t->cuotas[2]->esGracia)->toBeTrue();
    mf_invariantes($t);
});

it('gracia de capital e interés con interés capitalizado', function () {
    // Cuota 1: 12000 × 0.02 = 240.00 capitalizado → 12,240.00 ; cuota 2: 12240 × 0.02 = 244.80 → 12,484.80
    // Anualidad de 12,484.80 en 4 periodos = 3278.81 (referencia independiente)
    $t = mf_generar(mf_parametros('12000', '0.24', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 6,
        gracia: new PeriodoGracia(2, TipoGracia::CapitalEInteres, TratamientoInteresGracia::Capitalizar)));

    expect(mf_columna($t, 'interesCapitalizado'))->toBe(['240.00', '244.80', '0.00', '0.00', '0.00', '0.00']);
    expect(mf_columna($t, 'total'))->toBe(['0.00', '0.00', '3278.81', '3278.81', '3278.81', '3278.79']);
    expect(mf_columna($t, 'saldoFinal'))->toBe(['12240.00', '12484.80', '9455.69', '6365.99', '3214.50', '0.00']);
    expect((string) $t->totales->capital)->toBe('12484.80'); // = 12000 + 484.80 capitalizado
    mf_invariantes($t);
});

it('gracia de capital e interés con interés diferido a la primera cuota posterior', function () {
    // Interés de gracia 240 + 240 = 480 (sin generar interés) se suma a la cuota 3: 240 + 480 = 720.00
    // IVA 16 %: 720 × 0.16 = 115.20 ; capital cuota 3 = 3151.49 − 240 = 2911.49 ; total 2911.49 + 720 + 115.20 = 3746.69
    $t = mf_generar(mf_parametros('12000', '0.24', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 6, iva: '0.16',
        gracia: new PeriodoGracia(2, TipoGracia::CapitalEInteres, TratamientoInteresGracia::Diferir)));

    expect(mf_columna($t, 'total')[0])->toBe('0.00');
    expect(mf_columna($t, 'interes'))->toBe(['0.00', '0.00', '720.00', '181.77', '122.38', '61.79']);
    expect((string) $t->cuotas[2]->ivaInteres)->toBe('115.20');
    expect((string) $t->cuotas[2]->total)->toBe('3746.69');
    mf_invariantes($t);
});

it('gracia de capital con capital constante', function () {
    // 12,000 / 4 = 3000 ; interés 2 %: 240, 240, 240, 180, 120, 60
    $t = mf_generar(mf_parametros('12000', '0.24', MetodoAmortizacion::CapitalConstante, Frecuencia::Mensual, 6,
        gracia: new PeriodoGracia(2)));
    expect(mf_columna($t, 'capital'))->toBe(['0.00', '0.00', '3000.00', '3000.00', '3000.00', '3000.00']);
    expect(mf_columna($t, 'interes'))->toBe(['240.00', '240.00', '240.00', '180.00', '120.00', '60.00']);
    mf_invariantes($t);
});

it('rechaza gracia de interés en interés global y gracia ≥ plazo', function () {
    expect(fn () => mf_generar(mf_parametros('1000', '0.5', MetodoAmortizacion::InteresGlobal, Frecuencia::Semanal, 10,
        gracia: new PeriodoGracia(1, TipoGracia::CapitalEInteres))))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => mf_parametros('1000', '0.5', MetodoAmortizacion::CuotaNivelada, Frecuencia::Semanal, 3,
        gracia: new PeriodoGracia(3)))->toThrow(ExcepcionMotorFinanciero::class);
});

function mf_apertura(TratamientoCargoInicial $tratamiento): ConceptoConfigurado
{
    return new ConceptoConfigurado('apertura', TipoConcepto::Comision, BaseCalculoConcepto::PorcentajeMonto, '0.02',
        PeriodicidadConcepto::AlDesembolso, causaIva: true, tratamientoInicial: $tratamiento);
}

it('comisión por apertura descontada del desembolso con IVA', function () {
    // 10,000 × 2 % = 200.00 ; IVA 32.00 ; neto 10000 − 232 = 9768.00 ; principal y cuota sin cambio (888.49)
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, iva: '0.16',
        conceptos: [mf_apertura(TratamientoCargoInicial::DescontadoDelDesembolso)]));

    expect((string) $t->principal)->toBe('10000.00');
    expect((string) $t->desembolsoNeto)->toBe('9768.00');
    expect((string) $t->cargosIniciales[0]->concepto->monto)->toBe('200.00');
    expect((string) $t->cargosIniciales[0]->concepto->iva)->toBe('32.00');
    expect((string) $t->cuotaNivelada)->toBe('888.49');
    expect((string) $t->totales->cargosIniciales)->toBe('200.00');
    mf_invariantes($t);
});

it('comisión por apertura financiada: se suma al principal con su IVA', function () {
    // Principal = 10000 + 200 + 32 = 10232.00 ; anualidad 10232 × 0.01 / (1 − 1.01^−12) = 909.0960… → 909.10
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, iva: '0',
        conceptos: [mf_apertura(TratamientoCargoInicial::Financiado)]));
    $t16 = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, iva: '0.16',
        ivaSobreInteres: false, conceptos: [mf_apertura(TratamientoCargoInicial::Financiado)]));

    expect((string) $t->principal)->toBe('10200.00'); // IVA 0: 10000 + 200
    expect((string) $t16->principal)->toBe('10232.00');
    expect((string) $t16->desembolsoNeto)->toBe('10000.00');
    expect((string) $t16->cuotaNivelada)->toBe('909.10');
    expect(mf_columna($t16, 'total'))->toBe(array_fill(0, 12, '909.10'));
    mf_invariantes($t16);
});

it('cargos periódicos: seguro fijo exento y cargo % sobre saldo con IVA', function () {
    // Seguro 25.00 por cuota sin IVA. Cargo 0.5 % sobre saldo inicial con IVA 16 %:
    //   cuota 1: 10000 × 0.005 = 50.00, IVA 8.00 ; cuota 2: 9211.51 × 0.005 = 46.05755 → 46.06, IVA 7.3696 → 7.37
    // Total cuota 1 = 788.49 + 100.00 + 16.00 (IVA interés) + 25.00 + 50.00 + 8.00 = 987.49
    $conceptos = [
        new ConceptoConfigurado('seguro_vida', TipoConcepto::Seguro, BaseCalculoConcepto::MontoFijo, '25', causaIva: false),
        new ConceptoConfigurado('cargo_admin', TipoConcepto::CargoAdicional, BaseCalculoConcepto::PorcentajeSaldoInsoluto, '0.005'),
    ];
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 12, iva: '0.16', conceptos: $conceptos));

    $c1 = $t->cuotas[0];
    expect((string) $c1->conceptos[0]->monto)->toBe('25.00');
    expect((string) $c1->conceptos[0]->iva)->toBe('0.00');
    expect((string) $c1->conceptos[1]->monto)->toBe('50.00');
    expect((string) $c1->conceptos[1]->iva)->toBe('8.00');
    expect((string) $c1->total)->toBe('987.49');
    expect((string) $t->cuotas[1]->conceptos[1]->monto)->toBe('46.06');
    expect((string) $t->cuotas[1]->conceptos[1]->iva)->toBe('7.37');
    expect((string) $t->totales->conceptos['seguro_vida'])->toBe('300.00'); // 12 × 25
    mf_invariantes($t);
});

it('cargo periódico como % del monto original', function () {
    // 1 % de 10,000 = 100.00 en cada cuota, sin importar el saldo
    $c = new ConceptoConfigurado('cargo_fijo_pct', TipoConcepto::CargoAdicional, BaseCalculoConcepto::PorcentajeMonto, '0.01', causaIva: false);
    $t = mf_generar(mf_parametros('10000', '0.12', MetodoAmortizacion::CapitalConstante, Frecuencia::Mensual, 4, conceptos: [$c]));
    expect(array_map(fn ($q) => (string) $q->conceptos[0]->monto, $t->cuotas))->toBe(array_fill(0, 4, '100.00'));
});

it('rechaza cargos descontados que consumen el monto y conceptos mal configurados', function () {
    $todo = new ConceptoConfigurado('x', TipoConcepto::CargoInicial, BaseCalculoConcepto::MontoFijo, '1000', PeriodicidadConcepto::AlDesembolso, causaIva: false);
    expect(fn () => mf_generar(mf_parametros('1000', '0.1', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3, conceptos: [$todo])))
        ->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ConceptoConfigurado('c', TipoConcepto::Capital, BaseCalculoConcepto::MontoFijo, '1'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ConceptoConfigurado('c', TipoConcepto::IvaComision, BaseCalculoConcepto::MontoFijo, '1'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ConceptoConfigurado('c', TipoConcepto::Seguro, BaseCalculoConcepto::MontoFijo, '-1'))->toThrow(ExcepcionMotorFinanciero::class);
    $dup = new ConceptoConfigurado('d', TipoConcepto::Seguro, BaseCalculoConcepto::MontoFijo, '1');
    expect(fn () => mf_parametros('1000', '0.1', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 3, conceptos: [$dup, $dup]))->toThrow(ExcepcionMotorFinanciero::class);
});
