<?php

require_once __DIR__.'/Ayudantes.php';

use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\PeriodoGracia;
use App\Dominios\MotorFinanciero\Datos\SolicitudPrepago;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraPrepago;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use Brick\Math\BigDecimal;

/*
 * Pruebas de propiedades con semilla fija (deterministas): cientos de combinaciones generadas
 * verifican invariantes (sin negativos, Σ capital exacto, saldo final 0, continuidad de saldos,
 * total = suma de componentes) y determinismo (misma entrada → salida idéntica).
 */

function mf_huella(TablaAmortizacion $t): string
{
    $filas = [];
    foreach ($t->cuotas as $c) {
        $filas[] = implode('|', [
            $c->numero, Fechas::texto($c->fechaInicio), Fechas::texto($c->fechaVencimiento), $c->dias,
            $c->saldoInicial, $c->capital, $c->interes, $c->ivaInteres, $c->total, $c->saldoFinal, $c->interesCapitalizado,
            implode(',', array_map(fn ($m) => $m->codigo.'='.$m->monto.'+'.$m->iva, $c->conceptos)),
        ]);
    }

    return implode("\n", $filas).'#'.$t->principal.'#'.$t->desembolsoNeto;
}

/**
 * Genera parámetros aleatorios válidos a partir del generador sembrado.
 */
function mf_parametros_aleatorios(): array
{
    $metodos = MetodoAmortizacion::cases();
    $frecuencias = [Frecuencia::Semanal, Frecuencia::Catorcenal, Frecuencia::Quincenal, Frecuencia::Mensual, Frecuencia::Bimestral, Frecuencia::Trimestral];
    $convenciones = ConvencionDias::cases();

    $metodo = $metodos[mt_rand(0, count($metodos) - 1)];
    $frecuencia = $frecuencias[mt_rand(0, count($frecuencias) - 1)];
    $plazo = mt_rand(1, 60);
    $monto = (string) BigDecimal::ofUnscaledValue(mt_rand(10_000, 100_000_000), 2); // 100.00 – 1,000,000.00
    $tasa = (string) BigDecimal::ofUnscaledValue(mt_rand(0, 1_500_000), 6);           // 0 – 150 %
    $desembolso = Fechas::texto(Fechas::sumarDias(Fechas::de('2024-01-01'), mt_rand(0, 365 * 6)));
    $iva = mt_rand(0, 1) === 1 ? '0.16' : '0';

    $gracia = null;
    if ($plazo > 2 && mt_rand(0, 3) === 0) {
        $tipo = $metodo === MetodoAmortizacion::InteresGlobal ? TipoGracia::Capital : [TipoGracia::Capital, TipoGracia::CapitalEInteres][mt_rand(0, 1)];
        $gracia = new PeriodoGracia(mt_rand(1, min(3, $plazo - 1)), $tipo, [TratamientoInteresGracia::Capitalizar, TratamientoInteresGracia::Diferir][mt_rand(0, 1)]);
    }

    $conceptos = [];
    if (mt_rand(0, 1) === 1) {
        $conceptos[] = new ConceptoConfigurado('apertura', TipoConcepto::Comision, BaseCalculoConcepto::PorcentajeMonto, (string) BigDecimal::ofUnscaledValue(mt_rand(0, 500), 4),
            PeriodicidadConcepto::AlDesembolso, (bool) mt_rand(0, 1), [TratamientoCargoInicial::Financiado, TratamientoCargoInicial::DescontadoDelDesembolso][mt_rand(0, 1)]);
    }
    if (mt_rand(0, 1) === 1) {
        $conceptos[] = new ConceptoConfigurado('seguro', TipoConcepto::Seguro, BaseCalculoConcepto::MontoFijo, (string) BigDecimal::ofUnscaledValue(mt_rand(0, 9999), 2), causaIva: false);
    }
    if (mt_rand(0, 1) === 1) {
        $conceptos[] = new ConceptoConfigurado('cargo', TipoConcepto::CargoAdicional, BaseCalculoConcepto::PorcentajeSaldoInsoluto, (string) BigDecimal::ofUnscaledValue(mt_rand(0, 100), 4));
    }

    return [
        'monto' => $monto, 'tasa' => $tasa, 'metodo' => $metodo, 'frecuencia' => $frecuencia, 'plazo' => $plazo,
        'desembolso' => $desembolso, 'convencion' => $convenciones[mt_rand(0, count($convenciones) - 1)], 'iva' => $iva,
        'conceptos' => $conceptos, 'gracia' => $gracia,
        'cuotaIncluyeIva' => $metodo === MetodoAmortizacion::CuotaNivelada && mt_rand(0, 3) === 0,
    ];
}

function mf_construir(array $a)
{
    return mf_parametros($a['monto'], $a['tasa'], $a['metodo'], $a['frecuencia'], $a['plazo'], $a['desembolso'],
        convencion: $a['convencion'], iva: $a['iva'], conceptos: $a['conceptos'], gracia: $a['gracia'], cuotaIncluyeIva: $a['cuotaIncluyeIva']);
}

/**
 * Genera la tabla; si el motor la rechaza solo se acepta el rechazo documentado de amortización
 * negativa (cuota nivelada con días reales, tasa muy alta y plazo largo). Devuelve null en ese caso.
 */
function mf_generar_o_rechazo(array $args): ?TablaAmortizacion
{
    try {
        return mf_generar(mf_construir($args));
    } catch (ExcepcionMotorFinanciero $e) {
        expect($e->getMessage())->toBe(GeneradorTablaAmortizacion::MENSAJE_AMORTIZACION_NEGATIVA);
        expect($args['metodo'])->toBe(MetodoAmortizacion::CuotaNivelada);
        expect($args['convencion'])->not->toBe(ConvencionDias::Periodica);

        return null;
    }
}

it('cumple invariantes en 400 combinaciones aleatorias y es determinista', function () {
    mt_srand(424242);
    $rechazos = 0;
    for ($i = 0; $i < 400; $i++) {
        $args = mf_parametros_aleatorios();
        $t1 = mf_generar_o_rechazo($args);
        if ($t1 === null) {
            $rechazos++;

            continue;
        }
        $t2 = mf_generar(mf_construir($args));

        mf_invariantes($t1);
        expect(count($t1->cuotas))->toBe($args['plazo']);
        expect(mf_huella($t2))->toBe(mf_huella($t1));
        expect($t1->desembolsoNeto->isPositive())->toBeTrue();
    }
    expect($rechazos)->toBeLessThan(20); // solo combinaciones extremas (tasas > 70 % y plazos largos)
});

it('rechaza explícitamente la amortización negativa y la misma combinación con convención periódica sí cierra', function () {
    $args = ['monto' => '155757.66', 'tasa' => '1.404865', 'metodo' => MetodoAmortizacion::CuotaNivelada, 'frecuencia' => Frecuencia::Mensual,
        'plazo' => 41, 'desembolso' => '2027-05-06', 'convencion' => ConvencionDias::Real360, 'iva' => '0.16', 'conceptos' => [],
        'gracia' => null, 'cuotaIncluyeIva' => true];
    expect(fn () => mf_generar(mf_construir($args)))->toThrow(ExcepcionMotorFinanciero::class, GeneradorTablaAmortizacion::MENSAJE_AMORTIZACION_NEGATIVA);

    $args['convencion'] = ConvencionDias::Periodica;
    mf_invariantes(mf_generar(mf_construir($args)));
});

it('mantiene invariantes con montos y tasas muy grandes y muy precisos', function (MetodoAmortizacion $metodo, ConvencionDias $convencion) {
    $p = mf_parametros('123456789012.34', '0.123456789012', $metodo, Frecuencia::Mensual, 360, '2024-02-29', convencion: $convencion, iva: '0.16');
    $t = mf_generar($p);

    mf_invariantes($t);
    expect(count($t->cuotas))->toBe(360);
    expect((string) $t->totales->capital)->toBe('123456789012.34');
    expect(mf_huella(mf_generar($p)))->toBe(mf_huella($t));
})->with([
    [MetodoAmortizacion::CuotaNivelada, ConvencionDias::Periodica],
    [MetodoAmortizacion::CuotaNivelada, ConvencionDias::RealReal],
    [MetodoAmortizacion::CapitalConstante, ConvencionDias::Real365],
    [MetodoAmortizacion::InteresGlobal, ConvencionDias::Treinta360],
    [MetodoAmortizacion::AlVencimiento, ConvencionDias::Real360],
]);

it('valor de un centavo y tasas mínimas no producen negativos', function () {
    $t = mf_generar(mf_parametros('0.01', '0.000000000001', MetodoAmortizacion::CuotaNivelada, Frecuencia::Mensual, 1));
    mf_invariantes($t);
    expect((string) $t->cuotas[0]->total)->toBe('0.01');
});

it('los recálculos por abono anticipado conservan el saldo exacto en combinaciones aleatorias', function () {
    mt_srand(777);
    $calc = new CalculadoraPrepago;
    $hechos = 0;
    for ($i = 0; $i < 150; $i++) {
        $args = mf_parametros_aleatorios();
        $args['gracia'] = null;
        $args['plazo'] = max(2, $args['plazo']);
        if ($args['metodo'] === MetodoAmortizacion::InteresGlobal) {
            $args['metodo'] = MetodoAmortizacion::CuotaNivelada;
        }
        $p = mf_construir($args);
        $t = mf_generar_o_rechazo($args);
        if ($t === null) {
            continue;
        }

        $pagadas = mt_rand(0, $args['plazo'] - 1);
        $actual = $t->cuotas[$pagadas];
        $dias = Fechas::diasEntre($actual->fechaInicio, $actual->fechaVencimiento);
        $fecha = Fechas::sumarDias($actual->fechaInicio, mt_rand(0, $dias - 1));
        $abono = BigDecimal::ofUnscaledValue(mt_rand(1, (int) (string) $actual->saldoInicial->getUnscaledValue()), 2);
        $tipo = $args['metodo'] === MetodoAmortizacion::AlVencimiento ? TipoRecalculoPrepago::ReduccionCuota : [TipoRecalculoPrepago::ReduccionCuota, TipoRecalculoPrepago::ReduccionPlazo][mt_rand(0, 1)];

        $r = $calc->recalcular(new SolicitudPrepago($p, $t, $pagadas, $fecha, $abono, $tipo));

        $saldo = $r->saldoNuevo;
        $suma = BigDecimal::zero();
        foreach ($r->cuotas as $c) {
            expect((string) $c->saldoInicial)->toBe((string) $saldo);
            foreach ([$c->capital, $c->interes, $c->ivaInteres, $c->total, $c->saldoFinal] as $v) {
                expect($v->isNegative())->toBeFalse();
            }
            $saldo = $c->saldoFinal;
            $suma = $suma->plus($c->capital);
        }
        expect($saldo->isZero())->toBeTrue();
        expect($suma->isEqualTo($r->saldoNuevo))->toBeTrue();
        expect(count($r->cuotas) <= $args['plazo'] - $pagadas)->toBeTrue();
        $hechos++;
    }
    expect($hechos)->toBeGreaterThan(120); // el resto: rechazo documentado al generar la tabla base
});
