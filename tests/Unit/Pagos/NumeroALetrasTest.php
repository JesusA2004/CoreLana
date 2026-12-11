<?php

use App\Dominios\Pagos\Servicios\NumeroALetras;
use Brick\Math\BigDecimal;

/*
 * Importe con letra (recibo oficial). Resultados escritos a mano según la norma de uso en México:
 * apócope «UN»/«VEINTIÚN» ante «PESOS», «CIEN» exacto, «MIL» sin «UN», «DE PESOS» tras millones exactos.
 */
it('expresa importes con letra en español', function (string $importe, string $esperado) {
    expect(NumeroALetras::pesos($importe))->toBe($esperado);
})->with([
    ['1234.56', 'MIL DOSCIENTOS TREINTA Y CUATRO PESOS 56/100 M.N.'],
    ['1000000.00', 'UN MILLÓN DE PESOS 00/100 M.N.'],
    ['21.00', 'VEINTIÚN PESOS 00/100 M.N.'],
    ['101.01', 'CIENTO UN PESOS 01/100 M.N.'],
    ['1.00', 'UN PESO 00/100 M.N.'],
    ['0.50', 'CERO PESOS 50/100 M.N.'],
    ['100.00', 'CIEN PESOS 00/100 M.N.'],
    ['15.00', 'QUINCE PESOS 00/100 M.N.'],
    ['16.10', 'DIECISÉIS PESOS 10/100 M.N.'],
    ['31.00', 'TREINTA Y UN PESOS 00/100 M.N.'],
    ['888.49', 'OCHOCIENTOS OCHENTA Y OCHO PESOS 49/100 M.N.'],
    ['1001.00', 'MIL UN PESOS 00/100 M.N.'],
    ['21000.00', 'VEINTIÚN MIL PESOS 00/100 M.N.'],
    ['100000.00', 'CIEN MIL PESOS 00/100 M.N.'],
    ['999999.99', 'NOVECIENTOS NOVENTA Y NUEVE MIL NOVECIENTOS NOVENTA Y NUEVE PESOS 99/100 M.N.'],
    ['1001000.00', 'UN MILLÓN MIL PESOS 00/100 M.N.'],
    ['2000000.00', 'DOS MILLONES DE PESOS 00/100 M.N.'],
    ['2500000.00', 'DOS MILLONES QUINIENTOS MIL PESOS 00/100 M.N.'],
    ['1000000000.00', 'MIL MILLONES DE PESOS 00/100 M.N.'],
    ['7', 'SIETE PESOS 00/100 M.N.'],
]);

it('acepta BigDecimal y rechaza negativos', function () {
    expect(NumeroALetras::pesos(BigDecimal::of('22.20')))->toBe('VEINTIDÓS PESOS 20/100 M.N.');
    expect(fn () => NumeroALetras::pesos('-1.00'))->toThrow(InvalidArgumentException::class);
});
