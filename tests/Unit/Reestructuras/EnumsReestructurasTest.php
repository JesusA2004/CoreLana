<?php

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura as E;
use App\Dominios\Reestructuras\Enums\TipoReestructura as T;
use App\Dominios\Reestructuras\Servicios\DocumentosReestructura;

it('define la máquina de estados de la solicitud', function () {
    expect(E::Borrador->puedePasarA(E::Simulada))->toBeTrue()
        ->and(E::Simulada->puedePasarA(E::Simulada))->toBeTrue()
        ->and(E::Simulada->puedePasarA(E::EnAutorizacion))->toBeTrue()
        ->and(E::EnAutorizacion->puedePasarA(E::Autorizada))->toBeTrue()
        ->and(E::EnAutorizacion->puedePasarA(E::Rechazada))->toBeTrue()
        ->and(E::Autorizada->puedePasarA(E::Aplicada))->toBeTrue()
        ->and(E::Borrador->puedePasarA(E::Aplicada))->toBeFalse()
        ->and(E::Simulada->puedePasarA(E::Autorizada))->toBeFalse()
        ->and(E::EnAutorizacion->puedePasarA(E::Aplicada))->toBeFalse()
        ->and(E::Aplicada->puedePasarA(E::Cancelada))->toBeFalse()
        ->and(E::Rechazada->puedePasarA(E::Simulada))->toBeFalse()
        ->and(E::Cancelada->puedePasarA(E::Borrador))->toBeFalse();
});

it('describe cada tipo de reestructura', function () {
    expect(T::Renovacion->creaCreditoNuevo())->toBeTrue()
        ->and(T::Unificacion->creaCreditoNuevo())->toBeTrue()
        ->and(T::Reestructura->creaCreditoNuevo())->toBeFalse()
        ->and(T::Unificacion->minimoCreditos())->toBe(2)
        ->and(T::Castigo->maximoCreditos())->toBe(1)
        ->and(T::Condonacion->permisoAutorizar())->toBe('reestructuras.condonacion.autorizar')
        ->and(T::Renovacion->operacionBloqueo())->toBe('renovacion')
        ->and(T::Castigo->operacionBloqueo())->toBeNull()
        ->and(T::Castigo->tipoRelacion())->toBeNull();
});

it('sustituye solo marcadores de la lista blanca', function () {
    expect(DocumentosReestructura::sustituir("A {{cliente}} {{ desconocido }} {{tasa}}\n\nB", ['cliente' => 'Ana', 'tasa' => '12.00 %']))
        ->toBe(['A Ana  12.00 %', 'B']);
});
