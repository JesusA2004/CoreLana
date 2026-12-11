<?php

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Enums\PeriodicidadGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Servicios\LectorCfdi;
use Carbon\CarbonImmutable;

/* Pruebas puras (sin base de datos) del dominio Gastos. */

function datosGastoUnit(mixed $subtotal, mixed $iva = '0', mixed $empleado = null): DatosGasto
{
    return new DatosGasto(1, 1, 'Gasolina', $subtotal, $iva, '2026-12-10', MedioPagoGasto::EfectivoCaja, montoEmpleado: $empleado);
}

it('calcula total y parte de la empresa en decimal exacto', function () {
    $d = datosGastoUnit('1234.56', '197.53', '31.09');

    expect((string) $d->total)->toBe('1432.09')          // 1234.56 + 197.53
        ->and((string) $d->montoEmpresa)->toBe('1401.00') // 1432.09 − 31.09
        ->and($d->fechaGasto->toDateString())->toBe('2026-12-10');
});

it('rechaza float, más de 2 decimales, negativos y reparto que deja a la empresa en cero', function () {
    expect(fn () => datosGastoUnit(100.10))->toThrow(InvalidArgumentException::class, 'float')
        ->and(fn () => datosGastoUnit('10.001'))->toThrow(InvalidArgumentException::class, '2 decimales')
        ->and(fn () => datosGastoUnit('-1.00'))->toThrow(InvalidArgumentException::class, 'negativo')
        ->and(fn () => datosGastoUnit('0.00'))->toThrow(InvalidArgumentException::class, 'mayor a cero')
        ->and(fn () => datosGastoUnit('100.00', '16.00', '116.00'))->toThrow(InvalidArgumentException::class, 'empresa');
});

it('define la máquina de estados del gasto y su estatus Lendus', function () {
    expect(EstadoGasto::Borrador->puedeIrA(EstadoGasto::Solicitado))->toBeTrue()
        ->and(EstadoGasto::Borrador->puedeIrA(EstadoGasto::Pagado))->toBeFalse()
        ->and(EstadoGasto::Autorizado->puedeIrA(EstadoGasto::Pagado))->toBeTrue()
        ->and(EstadoGasto::Pagado->puedeIrA(EstadoGasto::Reversado))->toBeTrue()
        ->and(EstadoGasto::Reversado->siguientes())->toBe([])
        ->and(EstadoGasto::Cancelado->siguientes())->toBe([])
        ->and(EstadoGasto::Solicitado->estatusLendus())->toBe('PENDIENTE')
        ->and(EstadoGasto::Comprobado->estatusLendus())->toBe('APLICADO')
        ->and(EstadoGasto::Rechazado->estatusLendus())->toBe('CANCELADO');
});

it('calcula periodos de recurrencia sin desbordar meses cortos', function () {
    $mensual = PeriodicidadGasto::Mensual->periodos(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-04-30'), 31);
    expect(array_map(fn (CarbonImmutable $f) => $f->toDateString(), $mensual))->toBe([
        '2027-01' => '2027-01-31', '2027-02' => '2027-02-28', '2027-03' => '2027-03-31', '2027-04' => '2027-04-30',
    ]);

    $trimestral = PeriodicidadGasto::Trimestral->periodos(CarbonImmutable::parse('2026-03-10'), CarbonImmutable::parse('2026-12-31'), 15);
    expect(array_keys($trimestral))->toBe(['2026-03', '2026-06', '2026-09', '2026-12']);

    $quincenal = PeriodicidadGasto::Quincenal->periodos(CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-02-28'), 15);
    expect(array_map(fn (CarbonImmutable $f) => $f->toDateString(), $quincenal))->toBe(['2026-02-Q1' => '2026-02-15', '2026-02-Q2' => '2026-02-28']);

    $semanal = PeriodicidadGasto::Semanal->periodos(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-14'), 1);
    expect(array_map(fn (CarbonImmutable $f) => $f->toDateString(), $semanal))->toBe(['2026-W50' => '2026-12-07', '2026-W51' => '2026-12-14']);
});

function cfdiUnit(string $atributosRaiz = 'Version="4.0" SubTotal="100.00" Total="116.00"', string $timbre = 'UUID="11111111-2222-4333-8444-555555555555"'): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" '.$atributosRaiz.' Fecha="2026-12-01T09:00:00" Moneda="MXN" TipoDeComprobante="I">'
        .'<cfdi:Emisor Rfc="aaa010101aaa" Nombre="PROVEEDOR"/><cfdi:Receptor Rfc="FEJ200101AB1"/>'
        .'<cfdi:Impuestos TotalImpuestosTrasladados="16.00"><cfdi:Traslados>'
        .'<cfdi:Traslado Base="100.00" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.160000" Importe="16.00"/>'
        .'<cfdi:Traslado Base="100.00" Impuesto="003" TipoFactor="Tasa" TasaOCuota="0.080000" Importe="8.00"/>'
        .'</cfdi:Traslados></cfdi:Impuestos>'
        .'<cfdi:Complemento><tfd:TimbreFiscalDigital Version="1.1" '.$timbre.'/></cfdi:Complemento>'
        .'</cfdi:Comprobante>';
}

it('lee un CFDI 4.0: RFC, totales, solo IVA (impuesto 002) y folio fiscal', function () {
    $c = (new LectorCfdi)->leer(cfdiUnit());

    expect($c['version'])->toBe('4.0')
        ->and($c['uuid'])->toBe('11111111-2222-4333-8444-555555555555')
        ->and($c['rfc_emisor'])->toBe('AAA010101AAA')
        ->and($c['rfc_receptor'])->toBe('FEJ200101AB1')
        ->and((string) $c['subtotal'])->toBe('100.00')
        ->and((string) $c['iva'])->toBe('16.00')
        ->and((string) $c['total'])->toBe('116.00')
        ->and($c['tipo_comprobante'])->toBe('I');
});

it('rechaza XML que no es CFDI, sin timbre, con entidades o con montos inválidos', function () {
    $lector = new LectorCfdi;

    expect(fn () => $lector->leer('no es xml'))->toThrow(ErrorGasto::class)
        ->and(fn () => $lector->leer('<?xml version="1.0"?><factura/>'))->toThrow(ErrorGasto::class, 'CFDI')
        ->and(fn () => $lector->leer(cfdiUnit(timbre: 'UUID="no-es-uuid"')))->toThrow(ErrorGasto::class, 'timbrado')
        ->and(fn () => $lector->leer(cfdiUnit('Version="4.0" SubTotal="1e3" Total="116.00"')))->toThrow(ErrorGasto::class)
        ->and(fn () => $lector->leer(cfdiUnit('Version="2.0" SubTotal="100.00" Total="116.00"')))->toThrow(ErrorGasto::class)
        ->and(fn () => $lector->leer('<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x "y">]><a>&x;</a>'))->toThrow(ErrorGasto::class, 'DOCTYPE');
});
