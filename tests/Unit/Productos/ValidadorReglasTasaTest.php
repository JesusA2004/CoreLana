<?php

use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Servicios\ValidadorReglasTasa;
use Brick\Math\BigDecimal;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Regla en memoria (sin BD): solo atributos para el validador.
 *
 * @param  array<string, mixed>  $a
 */
function reglaEnMemoria(array $a): ReglaTasa
{
    $r = new ReglaTasa;
    $r->forceFill(array_merge(['prioridad' => 1, 'tasa_anual' => '1'], $a));

    return $r;
}

it('rangos decimales inclusivos con NULL como infinito', function (?string $a1, ?string $a2, ?string $b1, ?string $b2, bool $esperado) {
    $d = fn (?string $x) => $x === null ? null : BigDecimal::of($x);
    expect(ValidadorReglasTasa::rangosDecimales($d($a1), $d($a2), $d($b1), $d($b2)))->toBe($esperado);
})->with([
    'contiguos al centavo' => ['1000.00', '4999.99', '5000.00', '20000.00', false],
    'comparten extremo' => ['1000.00', '5000.00', '5000.00', '20000.00', true],
    'contenido' => ['1000.00', '20000.00', '5000.00', '6000.00', true],
    'sin límite superior' => ['1000.00', null, '50000.00', '60000.00', true],
    'sin límites' => [null, null, '1.00', '2.00', true],
    'disjuntos' => ['1.00', '2.00', '3.00', '4.00', false],
]);

it('rangos enteros inclusivos (plazo/ciclo)', function () {
    expect(ValidadorReglasTasa::rangosEnteros(4, 12, 13, 24))->toBeFalse()
        ->and(ValidadorReglasTasa::rangosEnteros(4, 12, 12, 24))->toBeTrue()
        ->and(ValidadorReglasTasa::rangosEnteros(null, 3, 4, null))->toBeFalse()
        ->and(ValidadorReglasTasa::rangosEnteros(null, null, 4, null))->toBeTrue();
});

it('listas: NULL = todas; intersección vacía = disjuntas', function () {
    expect(ValidadorReglasTasa::listas(null, ['A']))->toBeTrue()
        ->and(ValidadorReglasTasa::listas(['A', 'B'], ['B']))->toBeTrue()
        ->and(ValidadorReglasTasa::listas(['A'], ['B']))->toBeFalse();
});

it('dos reglas se traslapan solo si coinciden en prioridad y en todas las dimensiones', function () {
    $v = new ValidadorReglasTasa;
    $base = ['monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'frecuencias' => ['semanal']];

    expect($v->seTraslapan(reglaEnMemoria($base), reglaEnMemoria($base)))->toBeTrue()
        ->and($v->seTraslapan(reglaEnMemoria($base), reglaEnMemoria([...$base, 'prioridad' => 2])))->toBeFalse()
        ->and($v->seTraslapan(reglaEnMemoria($base), reglaEnMemoria([...$base, 'frecuencias' => ['mensual']])))->toBeFalse()
        ->and($v->seTraslapan(reglaEnMemoria($base), reglaEnMemoria([...$base, 'ciclo_minimo' => 3])))->toBeTrue()
        ->and($v->seTraslapan(reglaEnMemoria([...$base, 'ciclo_maximo' => 2]), reglaEnMemoria([...$base, 'ciclo_minimo' => 3])))->toBeFalse()
        ->and($v->seTraslapan(reglaEnMemoria([...$base, 'sucursales' => ['01a00000-0000-7000-8000-000000000001']]), reglaEnMemoria([...$base, 'sucursales' => ['01a00000-0000-7000-8000-000000000002']])))->toBeFalse();
});

it('erroresConjunto informa cada par ambiguo', function () {
    $v = new ValidadorReglasTasa;
    $reglas = [
        reglaEnMemoria(['nombre' => 'A', 'monto_minimo' => '1000.00', 'monto_maximo' => '5000.00']),
        reglaEnMemoria(['nombre' => 'B', 'monto_minimo' => '5000.00', 'monto_maximo' => '9000.00']),
        reglaEnMemoria(['nombre' => 'C', 'monto_minimo' => '9000.01']),
    ];

    expect($v->erroresConjunto($reglas))->toHaveCount(1)
        ->and($v->erroresConjunto($reglas)[0])->toContain('A y B');
});
