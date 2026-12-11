<?php

it('el endpoint de readiness reporta componentes', function () {
    $this->getJson('/listo')
        ->assertOk()
        ->assertJsonPath('estado', 'listo')
        ->assertJsonPath('componentes.base_datos', 'ok');
});

it('propaga el correlation id recibido o genera uno', function () {
    $this->getJson('/listo', ['X-Correlation-Id' => 'prueba-correlacion-123'])
        ->assertHeader('X-Correlation-Id', 'prueba-correlacion-123');

    $respuesta = $this->getJson('/listo', ['X-Correlation-Id' => 'x']);
    expect($respuesta->headers->get('X-Correlation-Id'))->not->toBe('x')->toHaveLength(36);
});
