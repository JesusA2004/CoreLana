<?php

use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\ReglaQuincenal;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\CalendarioHabilEnMemoria;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;

/*
 * Fechas esperadas verificadas a mano con un calendario (días de la semana comprobados:
 * 2026-02-28 sábado, 2026-05-31 domingo, 2026-02-16 lunes, 2026-01-01 jueves).
 */

function mf_fechas(ConfiguracionCalendario $c, ?GeneradorCalendario $g = null): array
{
    return array_map(fn ($p) => Fechas::texto($p->fechaVencimiento), ($g ?? new GeneradorCalendario)->generar($c));
}

it('genera vencimientos mensuales con recorte a fin de mes (31-ene → 28-feb → 31-mar)', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Mensual, 6, '2026-01-31')))
        ->toBe(['2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30', '2026-07-31']);
});

it('usa el 29 de febrero en año bisiesto', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Mensual, 2, '2028-01-31')))
        ->toBe(['2028-02-29', '2028-03-31']);
});

it('no convierte en fin de mes un día 28 o 30 que solo coincide con febrero', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Mensual, 3, '2026-01-28')))
        ->toBe(['2026-02-28', '2026-03-28', '2026-04-28']);
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Mensual, 3, '2026-01-30')))
        ->toBe(['2026-02-28', '2026-03-30', '2026-04-30']);
});

it('aplica la regla fin de mes configurable desde el primer pago', function () {
    $con = new ConfiguracionCalendario(Frecuencia::Mensual, 3, '2026-04-01', '2026-04-30', reglaFinDeMes: true);
    $sin = new ConfiguracionCalendario(Frecuencia::Mensual, 3, '2026-04-01', '2026-04-30', reglaFinDeMes: false);

    expect(mf_fechas($con))->toBe(['2026-04-30', '2026-05-31', '2026-06-30']);
    expect(mf_fechas($sin))->toBe(['2026-04-30', '2026-05-30', '2026-06-30']);
});

it('genera semanal (+7) y catorcenal (+14)', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Semanal, 3, '2026-01-05')))
        ->toBe(['2026-01-12', '2026-01-19', '2026-01-26']);
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Catorcenal, 3, '2026-01-05')))
        ->toBe(['2026-01-19', '2026-02-02', '2026-02-16']);
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Semanal, 2, '2026-01-05', '2026-01-10')))
        ->toBe(['2026-01-10', '2026-01-17']);
});

it('genera quincenal día 15 y fin de mes', function (string $desembolso, array $esperado) {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Quincenal, count($esperado), $desembolso)))->toBe($esperado);
})->with([
    'desde día 5' => ['2026-01-05', ['2026-01-15', '2026-01-31', '2026-02-15', '2026-02-28', '2026-03-15', '2026-03-31']],
    'desde día 20' => ['2026-01-20', ['2026-01-31', '2026-02-15', '2026-02-28', '2026-03-15']],
    'desde fin de mes' => ['2026-01-31', ['2026-02-15', '2026-02-28', '2026-03-15']],
    'desde día 15' => ['2026-01-15', ['2026-01-31', '2026-02-15']],
    'bisiesto' => ['2028-02-01', ['2028-02-15', '2028-02-29', '2028-03-15']],
]);

it('genera quincenal cada 15 días naturales', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Quincenal, 4, '2026-01-01', reglaQuincenal: ReglaQuincenal::CadaQuinceDias)))
        ->toBe(['2026-01-16', '2026-01-31', '2026-02-15', '2026-03-02']);
});

it('rechaza un primer pago quincenal que no es día 15 ni fin de mes', function () {
    mf_fechas(new ConfiguracionCalendario(Frecuencia::Quincenal, 2, '2026-01-01', '2026-01-20'));
})->throws(ExcepcionMotorFinanciero::class);

it('genera bimestral, trimestral y anual con recorte de fin de mes', function () {
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Bimestral, 3, '2026-12-31')))
        ->toBe(['2027-02-28', '2027-04-30', '2027-06-30']);
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Trimestral, 2, '2026-11-30')))
        ->toBe(['2027-02-28', '2027-05-31']);
    expect(mf_fechas(new ConfiguracionCalendario(Frecuencia::Anual, 2, '2027-01-01', '2028-02-29')))
        ->toBe(['2028-02-29', '2029-02-28']);
});

it('recorre al siguiente día hábil sin alterar la secuencia nominal', function () {
    $g = new GeneradorCalendario(new CalendarioHabilEnMemoria([], [6, 7]));
    $c = new ConfiguracionCalendario(Frecuencia::Mensual, 5, '2026-01-31', ajusteInhabil: AjusteDiaInhabil::SiguienteHabil);
    $periodos = $g->generar($c);

    // 28-feb sábado → 2-mar; 31-may domingo → 1-jun; las demás nominales intactas.
    expect(array_map(fn ($p) => Fechas::texto($p->fechaVencimiento), $periodos))
        ->toBe(['2026-03-02', '2026-03-31', '2026-04-30', '2026-06-01', '2026-06-30']);
    expect(Fechas::texto($periodos[0]->fechaNominal))->toBe('2026-02-28');
    // El periodo siguiente inicia en la fecha ajustada: 2-mar → 31-mar = 29 días.
    expect(Fechas::diasEntre($periodos[1]->fechaInicio, $periodos[1]->fechaVencimiento))->toBe(29);
});

it('adelanta al día hábil anterior y respeta feriados', function () {
    $g = new GeneradorCalendario(new CalendarioHabilEnMemoria(['2026-02-16'], [6, 7]));
    $siguiente = new ConfiguracionCalendario(Frecuencia::Semanal, 3, '2026-02-02', ajusteInhabil: AjusteDiaInhabil::SiguienteHabil);
    $anterior = new ConfiguracionCalendario(Frecuencia::Semanal, 3, '2026-02-02', ajusteInhabil: AjusteDiaInhabil::AnteriorHabil);
    $ninguno = new ConfiguracionCalendario(Frecuencia::Semanal, 3, '2026-02-02');

    expect(mf_fechas($siguiente, $g))->toBe(['2026-02-09', '2026-02-17', '2026-02-23']);
    expect(mf_fechas($anterior, $g))->toBe(['2026-02-09', '2026-02-13', '2026-02-23']);
    expect(mf_fechas($ninguno, $g))->toBe(['2026-02-09', '2026-02-16', '2026-02-23']);
});

it('falla cerrado si el ajuste hace colisionar dos vencimientos', function () {
    // Diaria desde jueves 1-ene: sábado 3 y domingo 4 se recorren ambos al lunes 5.
    $g = new GeneradorCalendario(new CalendarioHabilEnMemoria([], [6, 7]));
    $g->generar(new ConfiguracionCalendario(Frecuencia::Diaria, 4, '2026-01-01', ajusteInhabil: AjusteDiaInhabil::SiguienteHabil));
})->throws(ExcepcionMotorFinanciero::class);

it('rechaza primer pago no posterior al desembolso y plazo cero', function () {
    expect(fn () => new ConfiguracionCalendario(Frecuencia::Mensual, 3, '2026-01-31', '2026-01-31'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ConfiguracionCalendario(Frecuencia::Mensual, 0, '2026-01-31'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => Fechas::de('2026-02-30'))->toThrow(ExcepcionMotorFinanciero::class);
});

it('cuenta días 30E/360 y reales', function () {
    // 30E/360: 31-ene→28-feb: 30·1 + (28 − 30) = 28; 28-feb→31-mar: 30 + (30 − 28) = 32.
    expect(Fechas::dias30E360(Fechas::de('2026-01-31'), Fechas::de('2026-02-28')))->toBe(28);
    expect(Fechas::dias30E360(Fechas::de('2026-02-28'), Fechas::de('2026-03-31')))->toBe(32);
    expect(Fechas::dias30E360(Fechas::de('2026-01-15'), Fechas::de('2027-01-15')))->toBe(360);
    expect(Fechas::diasEntre(Fechas::de('2028-02-01'), Fechas::de('2028-03-01')))->toBe(29);
    expect(Fechas::diasEntre(Fechas::de('2026-02-01'), Fechas::de('2026-03-01')))->toBe(28);
});
