<?php

use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\OperadorRiesgo;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Servicios\Proveedores\MapaMop;
use App\Dominios\Riesgos\Servicios\Proveedores\ProveedorBuroSimulador;
use App\Dominios\Riesgos\Servicios\Proveedores\ValidadorEndpointBuro;
use Brick\Math\BigDecimal;
use Tests\TestCase;

uses(TestCase::class);

it('compara con operadores decimales exactos', function () {
    $o = BigDecimal::of('0.40');
    expect(OperadorRiesgo::MenorOIgual->cumple(BigDecimal::of('0.4'), $o))->toBeTrue()
        ->and(OperadorRiesgo::Menor->cumple(BigDecimal::of('0.400000000001'), $o))->toBeFalse()
        ->and(OperadorRiesgo::Igual->cumple(BigDecimal::of('1'), BigDecimal::of('1.000')))->toBeTrue()
        ->and(OperadorRiesgo::Distinto->cumple(BigDecimal::of('2'), BigDecimal::of('1')))->toBeTrue();
});

it('el resultado más severo domina', function () {
    expect(ResultadoRiesgo::Aprobar->peor(ResultadoRiesgo::Revisar))->toBe(ResultadoRiesgo::Revisar)
        ->and(ResultadoRiesgo::Rechazar->peor(ResultadoRiesgo::Revisar))->toBe(ResultadoRiesgo::Rechazar);
});

it('MOP a días de atraso', function () {
    expect([MapaMop::diasAtraso('01'), MapaMop::diasAtraso('04'), MapaMop::diasAtraso('07'), MapaMop::diasAtraso('97')])->toBe([0, 89, 365, 365]);
});

it('el simulador sin CURP usa RFC y es determinista; el tipo score solo trae score', function () {
    $s = fn (TipoConsultaBuro $t) => new SolicitudConsultaBuro($t, 'F1', 'fisica', 'Ana', 'Ruiz', null, '1985-11-20', null, 'RUAA851120XX1');
    $sim = new ProveedorBuroSimulador;
    $a = $sim->consultar($s(TipoConsultaBuro::Prospector));
    $b = $sim->consultar($s(TipoConsultaBuro::Prospector));
    $score = $sim->consultar($s(TipoConsultaBuro::Score));

    expect($a->score)->toBe($b->score)->and($a->folioProveedor)->toBe($b->folioProveedor)
        ->and($score->numCuentasAbiertas)->toBeNull()
        ->and(print_r($s(TipoConsultaBuro::Score), true))->not->toContain('RUAA851120');
});

it('valida endpoints contra la allowlist', function () {
    $p = new CatalogoProveedorBuro(['hosts_permitidos' => ['sandbox' => ['api.ejemplo.mx', 'otro.ejemplo.mx:4431'], 'produccion' => []]]);
    $v = new ValidadorEndpointBuro;

    expect($v->validar($p, 'sandbox', 'https://API.ejemplo.mx/v1/'))->toBe('https://api.ejemplo.mx/v1')
        ->and($v->validar($p, 'sandbox', 'https://otro.ejemplo.mx:4431'))->toBe('https://otro.ejemplo.mx:4431');
    foreach (['https://api.ejemplo.mx:8443', 'https://api.ejemplo.mx/v1?x=1', 'https://api.ejemplo.mx.evil.com', 'ftp://api.ejemplo.mx', 'https://api.ejemplo.mx/../x'] as $mala) {
        expect(fn () => $v->validar($p, 'sandbox', $mala))->toThrow(ErrorRiesgos::class);
    }
    expect(fn () => $v->validar($p, 'produccion', 'https://api.ejemplo.mx'))->toThrow(ErrorRiesgos::class);
});
