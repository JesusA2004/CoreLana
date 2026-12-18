<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas de Configuración (estudio de tickets y migración): requieren sesión, el permiso de la
 * pantalla y rinden el componente correcto. Cada operación vuelve a autorizar en la API.
 */

dataset('pantallas_configuracion', [
    'plantillas de ticket' => ['/impresion/plantillas', 'impresion/Plantillas', 'impresion.plantilla.ver'],
    'migración' => ['/migracion', 'migracion/Lotes', 'migracion.lote.ver'],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas_configuracion');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['caja.caja.ver']))->get($url)->assertForbidden();
})->with('pantallas_configuracion');

it('rinde el componente con el permiso', function (string $url, string $componente, string $permiso) {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, [$permiso]))->get($url)
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component($componente)->missing('auth.usuario.id'));
})->with('pantallas_configuracion');

it('el estudio y el lote reciben su uuid como prop y exigen permiso', function () {
    $empresa = Empresa::factory()->create();
    $uuid = '0190b9c6-1234-7abc-8def-0123456789ab';

    $this->actingAs(usuarioConPermisos($empresa, ['migracion.lote.ver']))->get("/impresion/plantillas/{$uuid}")->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['impresion.plantilla.ver']))->get("/impresion/plantillas/{$uuid}")
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('impresion/Estudio')->where('plantilla', $uuid));

    $this->actingAs(usuarioConPermisos($empresa, ['impresion.plantilla.ver']))->get("/migracion/{$uuid}")->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['migracion.lote.ver']))->get("/migracion/{$uuid}")
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('migracion/Lote')->where('lote', $uuid));
});

it('rechaza identificadores que no son uuid', function () {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['impresion.plantilla.ver']))->get('/impresion/plantillas/123')->assertNotFound();
    $this->actingAs(usuarioConPermisos($empresa, ['migracion.lote.ver']))->get('/migracion/abc')->assertNotFound();
});
