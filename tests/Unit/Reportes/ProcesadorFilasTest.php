<?php

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\DisenoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Escritores\FormatoValores;
use App\Dominios\Reportes\Servicios\ProcesadorFilas;

/*
| Agrupación sucursal → caja con subtotales (a mano):
|  A/C1: 10.10 + 0.20 = 10.30 (2)   A/C2: 5.00 (1)   A = 15.30 (3)
|  B/C1: 1000000000000.01 (1)        B = 1000000000000.01 (1)
|  Total = 1000000000015.31 (4)  — sin float (BigDecimal).
*/
it('emite grupos, subtotales por nivel y total general exactos', function () {
    $diseno = new DisenoReporte([new Columna('sucursal', 'Sucursal'), new Columna('caja', 'Caja'), new Columna('monto', 'Monto', T::Monto)], ['sucursal', 'caja'], etiquetasGrupo: ['sucursal' => 'Sucursal', 'caja' => 'Caja']);
    $filas = [
        ['sucursal' => 'A', 'caja' => 'C1', 'monto' => '10.10'],
        ['sucursal' => 'A', 'caja' => 'C1', 'monto' => '0.20'],
        ['sucursal' => 'A', 'caja' => 'C2', 'monto' => '5.00'],
        ['sucursal' => 'B', 'caja' => 'C1', 'monto' => '1000000000000.01'],
    ];
    $eventos = iterator_to_array((new ProcesadorFilas)->procesar($filas, $diseno), false);
    $resumen = array_map(fn ($e) => match ($e['tipo']) {
        'fila' => 'fila',
        'grupo' => $e['etiqueta'],
        default => $e['etiqueta'].' = '.$e['valores']['monto'].' ('.$e['conteo'].')',
    }, $eventos);

    expect($resumen)->toBe([
        'Sucursal: A', 'Caja: C1', 'fila', 'fila', 'Subtotal Caja: C1 = 10.30 (2)',
        'Caja: C2', 'fila', 'Subtotal Caja: C2 = 5.00 (1)', 'Subtotal Sucursal: A = 15.30 (3)',
        'Sucursal: B', 'Caja: C1', 'fila', 'Subtotal Caja: C1 = 1000000000000.01 (1)', 'Subtotal Sucursal: B = 1000000000000.01 (1)',
        'Total general = 1000000000015.31 (4)',
    ]);
});

it('protege contra inyección de fórmulas y convierte números sin perder exactitud', function () {
    expect(FormatoValores::seguro('=SUM(A1)'))->toBe("'=SUM(A1)")
        ->and(FormatoValores::seguro('+52 555'))->toBe("'+52 555")
        ->and(FormatoValores::seguro('-1+1'))->toBe("'-1+1")
        ->and(FormatoValores::seguro('@cmd'))->toBe("'@cmd")
        ->and(FormatoValores::seguro('Renta'))->toBe('Renta')
        ->and(FormatoValores::numeroExcel('1234.56', T::Monto))->toBe(1234.56)
        ->and(FormatoValores::numeroExcel('-0.10', T::Monto))->toBe(-0.1)
        ->and(FormatoValores::numeroExcel('42', T::Entero))->toBe(42)
        // 17 dígitos significativos: el double no lo representa → se escribe como texto.
        ->and(FormatoValores::numeroExcel('123456789012345.67', T::Monto))->toBeNull()
        ->and(FormatoValores::numeroExcel('=1+1', T::Monto))->toBeNull();
});
