<?php

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Enums\TipoPoliza;

const CONT_UUID_PRUEBA = '0191e8a0-0000-7000-8000-000000000001';

function contEventoUnitario(array $importes, array $extra = []): EventoContable
{
    return new EventoContable(...array_merge([
        'empresaId' => 1,
        'tipo' => 'pago.aplicado',
        'uuidOrigen' => CONT_UUID_PRUEBA,
        'fechaContable' => '2026-03-15',
        'importes' => $importes,
    ], $extra));
}

describe('EventoContable', function () {
    it('normaliza importes a escala 2 y fecha a date', function () {
        $evento = contEventoUnitario(['capital' => '100', 'interes' => '0.5']);

        expect((string) $evento->importes['capital'])->toBe('100.00')
            ->and((string) $evento->importes['interes'])->toBe('0.50')
            ->and($evento->fechaContable->toDateString())->toBe('2026-03-15');
    });

    it('rechaza float, negativos, más de 2 decimales y conceptos inválidos', function (array $importes) {
        contEventoUnitario($importes);
    })->with([
        'float' => [['capital' => 10.5]],
        'negativo' => [['capital' => '-1.00']],
        'tres decimales' => [['capital' => '1.005']],
        'concepto inválido' => [['Capital Vigente' => '1.00']],
        'vacío' => [[]],
    ])->throws(InvalidArgumentException::class);

    it('rechaza tipo, uuid, moneda o tipo de cambio inválidos', function (array $extra) {
        contEventoUnitario(['capital' => '1.00'], $extra);
    })->with([
        'tipo sin dominio' => [['tipo' => 'pago']],
        'uuid' => [['uuidOrigen' => 'no-es-uuid']],
        'moneda' => [['moneda' => 'mxn']],
        'tipo de cambio cero' => [['tipoCambio' => '0']],
        'fecha' => [['fechaContable' => '15/03/2026']],
    ])->throws(InvalidArgumentException::class);

    it('su hash no depende del orden de claves ni de conceptos en cero', function () {
        $a = contEventoUnitario(['capital' => '1.00', 'interes' => '2.00', 'seguro' => '0'], ['terceros' => ['principal' => new TerceroContable('credito', 1)]]);
        $b = contEventoUnitario(['interes' => '2', 'capital' => '1'], ['terceros' => ['principal' => new TerceroContable('credito', 1)]]);
        $c = contEventoUnitario(['capital' => '1.00', 'interes' => '2.01'], ['terceros' => ['principal' => new TerceroContable('credito', 1)]]);
        $d = contEventoUnitario(['capital' => '1.00', 'interes' => '2.00'], ['dimensiones' => new DimensionesContables(sucursalId: 4), 'terceros' => ['principal' => new TerceroContable('credito', 1)]]);

        expect($a->hash())->toBe($b->hash())
            ->and($a->hash())->not->toBe($c->hash())
            ->and($a->hash())->not->toBe($d->hash());
    });
});

describe('DatosPartida y TerceroContable', function () {
    it('exige exactamente uno de cargo o abono', function (string $cargo, string $abono) {
        new DatosPartida(1, $cargo, $abono);
    })->with([
        'ambos' => ['1.00', '1.00'],
        'ninguno' => ['0', '0'],
    ])->throws(InvalidArgumentException::class);

    it('no redondea en silencio', function () {
        new DatosPartida(1, '1.001', '0');
    })->throws(InvalidArgumentException::class, 'máximo 2 decimales');

    it('valida el tercero', function () {
        expect(fn () => new TerceroContable('Crédito', 1))->toThrow(InvalidArgumentException::class)
            ->and(fn () => new TerceroContable('credito'))->toThrow(InvalidArgumentException::class)
            ->and((new TerceroContable('credito', null, strtoupper(CONT_UUID_PRUEBA)))->aArreglo()['uuid'])->toBe(CONT_UUID_PRUEBA);
    });
});

describe('Enums', function () {
    it('define las transiciones de periodo y qué pólizas admite cada estado', function () {
        expect(EstadoPeriodo::Abierto->transicionesPermitidas())->toBe([EstadoPeriodo::EnCierre])
            ->and(EstadoPeriodo::Cerrado->transicionesPermitidas())->toBe([EstadoPeriodo::Abierto])
            ->and(EstadoPeriodo::EnCierre->admitePolizas(TipoPoliza::Diario))->toBeFalse()
            ->and(EstadoPeriodo::EnCierre->admitePolizas(TipoPoliza::Ajuste))->toBeTrue()
            ->and(EstadoPeriodo::Cerrado->admitePolizas(TipoPoliza::Ajuste))->toBeFalse();
    });

    it('asigna naturaleza habitual y letras de folio', function () {
        expect(TipoCuenta::Activo->naturalezaHabitual())->toBe(NaturalezaCuenta::Deudora)
            ->and(TipoCuenta::Ingreso->naturalezaHabitual())->toBe(NaturalezaCuenta::Acreedora)
            ->and(TipoPoliza::Reverso->letra())->toBe('R')
            ->and(TipoPoliza::manuales())->not->toContain(TipoPoliza::Reverso);
    });
});
