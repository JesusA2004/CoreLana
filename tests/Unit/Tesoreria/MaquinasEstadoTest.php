<?php

use App\Dominios\Tesoreria\Enums\AlcanceCuentaDeposito;
use App\Dominios\Tesoreria\Enums\EstadoTraslado;
use App\Dominios\Tesoreria\Enums\TipoTraslado;

it('define las transiciones permitidas de fondeos y remesas', function () {
    expect(EstadoTraslado::Solicitado->puedePasarA(EstadoTraslado::Autorizado))->toBeTrue()
        ->and(EstadoTraslado::Solicitado->puedePasarA(EstadoTraslado::Enviado))->toBeFalse()
        ->and(EstadoTraslado::Autorizado->puedePasarA(EstadoTraslado::Enviado))->toBeTrue()
        ->and(EstadoTraslado::Enviado->puedePasarA(EstadoTraslado::Cancelado))->toBeFalse()
        ->and(EstadoTraslado::Enviado->puedePasarA(EstadoTraslado::Recibido))->toBeTrue()
        ->and(EstadoTraslado::Recibido->esFinal())->toBeTrue()
        ->and(EstadoTraslado::Rechazado->esFinal())->toBeTrue();
});

it('nombra los eventos de traslado en pasado', function () {
    expect(TipoTraslado::Fondeo->evento('enviar'))->toBe('tesoreria.fondeo_enviado')
        ->and(TipoTraslado::Fondeo->evento('confirmar_recepcion'))->toBe('tesoreria.fondeo_recibido')
        ->and(TipoTraslado::Remesa->evento('solicitar'))->toBe('tesoreria.remesa_registrada')
        ->and(TipoTraslado::Remesa->evento('confirmar_recepcion'))->toBe('tesoreria.remesa_confirmada');
});

it('ordena los ámbitos de cuenta de depósito del más al menos específico', function () {
    $orden = collect(AlcanceCuentaDeposito::cases())->sortByDesc(fn ($a) => $a->prioridad())->map->value->values()->all();

    expect($orden)->toBe(['producto_sucursal', 'sucursal', 'producto', 'region', 'empresa'])
        ->and(AlcanceCuentaDeposito::deducir(null, 5, 7))->toBe(AlcanceCuentaDeposito::ProductoSucursal)
        ->and(AlcanceCuentaDeposito::deducir(3, null, null)->clave(3, null, null))->toBe('region:3');
});
