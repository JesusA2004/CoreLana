<?php

use App\Dominios\Sincronizacion\Datos\CobroDelDiaDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Dominios\Sincronizacion\Datos\PaginaCambios;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline as E;

it('la máquina de estados de operaciones offline solo permite las transiciones del ADR 0006', function () {
    expect(E::Recibida->puedeTransitarA(E::Aplicada))->toBeTrue()
        ->and(E::Recibida->puedeTransitarA(E::EnRevision))->toBeTrue()
        ->and(E::EnRevision->puedeTransitarA(E::Resuelta))->toBeTrue()
        ->and(E::EnRevision->puedeTransitarA(E::Recibida))->toBeTrue()
        ->and(E::Recibida->puedeTransitarA(E::Resuelta))->toBeFalse()
        ->and(E::Aplicada->transicionesPermitidas())->toBe([])
        ->and(E::Resuelta->esFinal())->toBeTrue()
        ->and(E::EnRevision->esFinal())->toBeFalse();
});

it('un manejador no puede devolver estados distintos ni omitir la observación', function () {
    expect(fn () => new ResultadoAplicacionOffline(E::Resuelta))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ResultadoAplicacionOffline(E::EnRevision))->toThrow(InvalidArgumentException::class);

    $r = ResultadoAplicacionOffline::enRevision('caja.sin_sucursal', 'Sin sucursal');
    expect($r->estado)->toBe(E::EnRevision)->and($r->observaciones[0]['codigo'])->toBe('caja.sin_sucursal');
});

it('minimiza PII en la cartera y normaliza montos como cadenas de 2 decimales', function () {
    expect(ElementoCarteraDispositivo::nombreCorto('  María José ', 'álvarez'))->toBe('María Á.')
        ->and(ElementoCarteraDispositivo::nombreCorto('Pedro', null))->toBe('Pedro')
        ->and(ElementoCarteraDispositivo::enmascararTelefono('+52 (55) 1234-5678'))->toBe('********5678')
        ->and(ElementoCarteraDispositivo::enmascararTelefono(null))->toBeNull();

    $cobro = new CobroDelDiaDispositivo('c', 4, '2026-12-10', '1250.5', '300.25', '2026-12-10T06:00:00Z');
    // 1250.50 + 300.25 = 1550.75 (a mano)
    expect($cobro->montoExigible)->toBe('1250.50')->and($cobro->total)->toBe('1550.75')->and($cobro->clave())->toBe('cobro:c:4');

    expect(fn () => new ElementoCarteraDispositivo('c', 'n', 'cl', str_repeat('x', 61), 's', 'vigente', '1', '1', '1', null, 0, 'x'))
        ->toThrow(InvalidArgumentException::class);
});

it('la página pública no expone huellas ni versión base', function () {
    $p = new PaginaCambios('cartera', [['clave' => 'credito:a', 'datos' => ['x' => 1]]], ['credito:b'], 'v3', 1, false, false, ['credito:a' => 'h', 'credito:b' => null], 2);
    expect($p->total())->toBe(2)->and(array_keys($p->aArreglo()))->toBe(['seccion', 'version_esquema', 'reinicio', 'upserts', 'eliminados', 'siguiente_cursor', 'hay_mas']);
});
