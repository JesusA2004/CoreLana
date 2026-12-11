<?php

use App\Dominios\MotorFinanciero\Datos\ContextoTasa;
use App\Dominios\MotorFinanciero\Datos\ReglaTasa;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Excepciones\ReglaTasaNoEncontrada;
use App\Dominios\MotorFinanciero\Servicios\ResolutorTasa;

/*
 * Semántica documentada: rangos mínimo/máximo INCLUSIVOS, vigencia inclusiva en ambos
 * extremos, prioridad menor = gana, empate → id menor.
 */

function mf_reglas(): array
{
    return [
        new ReglaTasa(1, 10, '0.60', montoMinimo: '1000', montoMaximo: '9999.99'),
        new ReglaTasa(2, 10, '0.55', tasaMoratoriaAnual: '1.10', montoMinimo: '10000', montoMaximo: '50000'),
        new ReglaTasa(4, 5, '0.50', cicloMinimo: 3, segmentos: ['comerciante']),
        new ReglaTasa(3, 5, '0.48', cicloMinimo: 3),
        new ReglaTasa(5, 1, '0.40', frecuencias: [Frecuencia::Semanal], vigenteDesde: '2026-01-01', vigenteHasta: '2026-06-30'),
        new ReglaTasa(6, 2, '0.45', plazoMinimo: 12, plazoMaximo: 24, sucursales: [7]),
    ];
}

function mf_ctx(string $monto, int $plazo = 6, Frecuencia $f = Frecuencia::Mensual, string $fecha = '2026-07-15', ?int $ciclo = 1, ?string $segmento = null, int|string|null $sucursal = null): ContextoTasa
{
    return new ContextoTasa($monto, $plazo, $f, $fecha, $ciclo, $segmento, $sucursal);
}

it('respeta límites de monto inclusivos', function (string $monto, int $idEsperado) {
    expect((new ResolutorTasa)->resolver(mf_reglas(), mf_ctx($monto))->id)->toBe($idEsperado);
})->with([
    'mínimo exacto' => ['1000', 1],
    'máximo exacto tramo 1' => ['9999.99', 1],
    'mínimo exacto tramo 2' => ['10000', 2],
    'máximo exacto tramo 2' => ['50000', 2],
]);

it('falla con excepción clara si ninguna regla aplica', function () {
    (new ResolutorTasa)->resolver(mf_reglas(), mf_ctx('50000.01'));
})->throws(ReglaTasaNoEncontrada::class, 'monto 50000.01');

it('falla por debajo del mínimo', function () {
    (new ResolutorTasa)->resolver(mf_reglas(), mf_ctx('999.99'));
})->throws(ReglaTasaNoEncontrada::class);

it('elige por prioridad y desempata por id', function () {
    $r = new ResolutorTasa;
    // Ciclo 3: aplican 1 (prio 10) y 3 (prio 5) → 3
    expect($r->resolver(mf_reglas(), mf_ctx('5000', ciclo: 3))->id)->toBe(3);
    // Ciclo 3 + comerciante: 3 y 4 ambas prio 5 → id menor (3) aunque 4 venga antes en la lista
    expect($r->resolver(mf_reglas(), mf_ctx('5000', ciclo: 3, segmento: 'comerciante'))->id)->toBe(3);
    expect(array_map(fn ($x) => $x->id, $r->candidatas(mf_reglas(), mf_ctx('5000', ciclo: 3, segmento: 'comerciante'))))->toBe([3, 4, 1]);
    // Determinismo con el orden de entrada invertido
    expect($r->resolver(array_reverse(mf_reglas()), mf_ctx('5000', ciclo: 3, segmento: 'comerciante'))->id)->toBe(3);
});

it('evalúa vigencia inclusiva y frecuencia', function () {
    $r = new ResolutorTasa;
    expect($r->resolver(mf_reglas(), mf_ctx('5000', f: Frecuencia::Semanal, fecha: '2026-06-30'))->id)->toBe(5);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', f: Frecuencia::Semanal, fecha: '2026-01-01'))->id)->toBe(5);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', f: Frecuencia::Semanal, fecha: '2026-07-01'))->id)->toBe(1);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', f: Frecuencia::Mensual, fecha: '2026-06-30'))->id)->toBe(1);
});

it('evalúa plazo inclusivo y sucursal; sin dato en contexto la regla restrictiva no aplica', function () {
    $r = new ResolutorTasa;
    expect($r->resolver(mf_reglas(), mf_ctx('5000', plazo: 12, sucursal: 7))->id)->toBe(6);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', plazo: 24, sucursal: '7'))->id)->toBe(6);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', plazo: 25, sucursal: 7))->id)->toBe(1);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', plazo: 12, sucursal: null))->id)->toBe(1);
    expect($r->resolver(mf_reglas(), mf_ctx('5000', plazo: 12, ciclo: null))->id)->toBe(1);
});

it('expone tasa moratoria opcional de la regla aplicada', function () {
    $regla = (new ResolutorTasa)->resolver(mf_reglas(), mf_ctx('20000'));
    expect((string) $regla->tasaAnual)->toBe('0.55');
    expect((string) $regla->tasaMoratoriaAnual)->toBe('1.10');
});

it('desempata ids de texto por strcmp y los enteros antes', function () {
    $reglas = [new ReglaTasa('b', 1, '0.3'), new ReglaTasa('a', 1, '0.2'), new ReglaTasa(9, 1, '0.1')];
    expect(array_map(fn ($x) => $x->id, (new ResolutorTasa)->candidatas($reglas, mf_ctx('5000'))))->toBe([9, 'a', 'b']);
});

it('rechaza reglas con rangos invertidos', function () {
    expect(fn () => new ReglaTasa(1, 1, '0.1', montoMinimo: '10', montoMaximo: '5'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ReglaTasa(1, 1, '0.1', plazoMinimo: 10, plazoMaximo: 5))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ReglaTasa(1, 1, '0.1', vigenteDesde: '2026-02-01', vigenteHasta: '2026-01-01'))->toThrow(ExcepcionMotorFinanciero::class);
    expect(fn () => new ReglaTasa(1, 1, '-0.1'))->toThrow(ExcepcionMotorFinanciero::class);
});
