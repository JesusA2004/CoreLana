<?php

use App\Dominios\Migracion\Enums\EstadoLote;
use App\Dominios\Migracion\Enums\TipoFuente;
use App\Dominios\Migracion\Servicios\Normalizador;
use App\Dominios\Migracion\Servicios\Plantillas;

/* Pruebas puras (sin base de datos). */

it('normaliza montos sin flotantes y rechaza más de 2 decimales', function () {
    expect(Normalizador::monto('$1,234.50'))->toBe('1234.50')
        ->and(Normalizador::monto(' 700 '))->toBe('700.00')
        ->and(Normalizador::monto('-15.5'))->toBe('-15.50')
        ->and(Normalizador::monto('10.005'))->toBeNull()
        ->and(Normalizador::monto('10.500'))->toBe('10.50')
        ->and(Normalizador::monto('abc'))->toBeNull()
        ->and(Normalizador::monto(null))->toBeNull()
        ->and(Normalizador::montoOCero(''))->toBe('0.00');
});

it('normaliza tasas como fracción y detecta porcentajes', function () {
    expect(Normalizador::tasa('0.12'))->toBe(['0.120000000000', false])
        ->and(Normalizador::tasa('12'))->toBe(['0.120000000000', true])
        ->and(Normalizador::tasa('86.4%'))->toBe(['0.864000000000', true])
        ->and(Normalizador::tasa('x')[0])->toBeNull();
});

it('normaliza fechas ISO, dd/mm/aaaa y seriales de Excel, rechazando fechas imposibles', function () {
    expect(Normalizador::fecha('2026-01-10'))->toBe('2026-01-10')
        ->and(Normalizador::fecha('10/01/2026'))->toBe('2026-01-10')
        ->and(Normalizador::fecha('46032'))->toBe('2026-01-10')
        ->and(Normalizador::fecha('31/02/2026'))->toBeNull()
        ->and(Normalizador::fecha('ayer'))->toBeNull();
});

it('normaliza códigos, enteros y sí/no', function () {
    expect(Normalizador::codigo(' oficína  centro '))->toBe('OFICINA CENTRO')
        ->and(Normalizador::entero('45'))->toBe(45)
        ->and(Normalizador::entero('4.5'))->toBeNull()
        ->and(Normalizador::siNo('SÍ'))->toBeTrue()
        ->and(Normalizador::siNo('no'))->toBeFalse();
});

it('plantillas: encabezados de Lendus y columnas por concepto', function () {
    expect(Plantillas::normalizarEncabezado("\u{FEFF}Saldo Interés Moratorio"))->toBe('saldo_interes_moratorio')
        ->and(Plantillas::normalizarEncabezado('Nombre(s)'))->toBe('nombre_s')
        ->and(Plantillas::archivos(TipoFuente::Cartera))->toBe(['saldos' => 'credito', 'calendario' => 'cuota'])
        ->and(array_keys(Plantillas::columnas('credito')))->toContain('saldo_capital', 'saldo_interes_ordinario', 'saldo_cargo_vencimiento')
        ->and(array_keys(Plantillas::columnas('cuota')))->toContain('c_capital', 'c_interes_moratorio');
});

it('máquina de estados del lote', function () {
    expect(EstadoLote::Simulado->puedePasarA(EstadoLote::Autorizado))->toBeTrue()
        ->and(EstadoLote::Validado->puedePasarA(EstadoLote::Autorizado))->toBeFalse()
        ->and(EstadoLote::Aplicado->puedePasarA(EstadoLote::Revertido))->toBeTrue()
        ->and(EstadoLote::Revertido->transiciones())->toBe([])
        ->and(EstadoLote::Cargado->puedePasarA(EstadoLote::Aplicando))->toBeFalse();
});
