<?php

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Database\Eloquent\Model;

it('rechaza float como entrada financiera', function () {
    Decimal::desdeEntrada(0.1);
})->throws(InvalidArgumentException::class);

it('rechaza cadenas no decimales', function () {
    Decimal::de('1e5');
})->throws(InvalidArgumentException::class);

it('redondea montos con el modo comercial por defecto', function (string $entrada, string $esperado) {
    expect((string) Decimal::monto($entrada))->toBe($esperado);
})->with([
    ['10.005', '10.01'],
    ['10.004', '10.00'],
    ['-10.005', '-10.01'],
    ['0.125', '0.13'],
]);

it('soporta redondeo bancario explícito', function () {
    expect((string) Decimal::monto('0.125', Decimal::modoRedondeo('BANCARIO')))->toBe('0.12');
});

it('mantiene precisión exacta donde float falla', function () {
    $suma = Decimal::sumar(['0.1', '0.2']);

    expect((string) $suma)->toBe('0.3')
        ->and((string) Decimal::dividir('1', '3'))->toBe('0.33333333333333333333');
});

it('maneja montos muy grandes sin pérdida', function () {
    $grande = Decimal::de('999999999999999999999.99')->plus('0.01');

    expect((string) $grande)->toBe('1000000000000000000000.00');
});

it('el cast no redondea silenciosamente al persistir', function () {
    $cast = new CastDecimal(2);
    $modelo = new class extends Model {};

    expect($cast->set($modelo, 'monto', '12.30', []))->toBe('12.30')
        ->and(fn () => $cast->set($modelo, 'monto', '12.345', []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $cast->set($modelo, 'monto', 12.3, []))->toThrow(InvalidArgumentException::class);
});
