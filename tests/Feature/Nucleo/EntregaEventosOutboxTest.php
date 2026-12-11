<?php

use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\PublicarEventoOutbox;
use Illuminate\Support\Facades\Event;

it('entrega el evento outbox por clase (escuchas auto-descubiertos) y por nombre', function () {
    $porClase = [];
    $porNombre = [];
    Event::listen(EventoOutbox::class, function (EventoOutbox $e) use (&$porClase) {
        $porClase[] = $e->tipo;
    });
    Event::listen('pruebas.algo_ocurrido', function (EventoOutbox $e) use (&$porNombre) {
        $porNombre[] = $e->tipo;
    });

    $evento = new EventoOutbox(
        uuid: (string) Str::uuid7(),
        empresaId: null,
        tipo: 'pruebas.algo_ocurrido',
        agregadoTipo: 'prueba',
        agregadoId: 1,
        carga: ['x' => 1],
        idCorrelacion: null,
    );

    app()->call([new PublicarEventoOutbox($evento), 'handle']);

    expect($porClase)->toBe(['pruebas.algo_ocurrido'])
        ->and($porNombre)->toBe(['pruebas.algo_ocurrido']);
});
