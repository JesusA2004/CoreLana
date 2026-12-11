<?php

use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Enums\EstadoConvenio;
use App\Dominios\Cobranza\Enums\EstadoPromesa;
use App\Dominios\Cobranza\Servicios\ColaCobranza;
use App\Dominios\Cobranza\Servicios\ServicioConvenios;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;

it('define las transiciones del convenio', function () {
    expect(EstadoConvenio::PendienteAutorizacion->puedePasarA(EstadoConvenio::Vigente))->toBeTrue()
        ->and(EstadoConvenio::PendienteAutorizacion->puedePasarA(EstadoConvenio::Cumplido))->toBeFalse()
        ->and(EstadoConvenio::Vigente->puedePasarA(EstadoConvenio::Roto))->toBeTrue()
        ->and(EstadoConvenio::Roto->transiciones())->toBe([])
        ->and(EstadoConvenio::Cumplido->puedePasarA(EstadoConvenio::Vigente))->toBeFalse();
});

it('marca como finales los estados evaluados de la promesa', function () {
    expect(array_map(fn (EstadoPromesa $e) => [$e->value, $e->esFinal()], EstadoPromesa::cases()))->toBe([
        ['pendiente', false], ['cumplida', true], ['parcial', true], ['incumplida', true], ['cancelada', true],
    ]);
});

it('acepta montos como cadena con hasta 2 decimales y rechaza float, exceso de decimales y no positivos', function () {
    expect((string) (new DatosPromesa('450', '2026-02-16'))->monto)->toBe('450.00')
        ->and((string) (new DatosPromesa('0.01', '2026-02-16'))->monto)->toBe('0.01');
    expect(fn () => new DatosPromesa('1.234', '2026-02-16'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DatosPromesa('0.00', '2026-02-16'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new DatosPromesa('abc', '2026-02-16'))->toThrow(InvalidArgumentException::class);
});

it('minimiza la PII del nombre en la cola y formatea montos del PDF sin float', function () {
    expect(ColaCobranza::nombreCorto('Juan Pérez López'))->toBe('Juan P.')
        ->and(ColaCobranza::nombreCorto('Ana'))->toBe('Ana')
        ->and(ColaCobranza::nombreCorto('  '))->toBe('')
        ->and(ServicioConvenios::formato('1234567.05'))->toBe('$1,234,567.05')
        ->and(ServicioConvenios::formato('400.00'))->toBe('$400.00');
});

it('deriva un uuid determinista y válido para la promesa capturada en una gestión offline', function () {
    $a = ServicioGestiones::uuidDerivado('0195f0a0-0000-7000-8000-000000000001');
    expect($a)->toBe(ServicioGestiones::uuidDerivado('0195f0a0-0000-7000-8000-000000000001'))
        ->and($a)->not->toBe(ServicioGestiones::uuidDerivado('0195f0a0-0000-7000-8000-000000000002'))
        ->and($a)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});
