<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas web de Cobranza y Rutas y campo: requieren sesión, el permiso de la pantalla y rinden
 * el componente correcto. Cada operación vuelve a autorizar en la API.
 */

dataset('pantallas_campo', [
    'cola del día' => ['/cobranza/cola', 'cobranza/Cola', ['cobranza.cola.ver_equipo']],
    'promesas' => ['/cobranza/promesas', 'cobranza/Promesas', ['cobranza.promesa.ver']],
    'convenios' => ['/cobranza/convenios', 'cobranza/Convenios', ['cobranza.convenio.ver']],
    'efectividad' => ['/cobranza/efectividad', 'cobranza/Efectividad', ['cobranza.meta.ver', 'cobranza.efectividad.ver_equipo']],
    'traspasos' => ['/cobranza/traspasos', 'cobranza/Traspasos', ['creditos.traspaso.ver']],
    'mapa de campo' => ['/rutas/mapa', 'rutas/Mapa', ['rutas.ubicacion.ver_equipo']],
    'rotaciones' => ['/rutas/rotaciones', 'rutas/Rotaciones', ['rutas.rotacion.ver']],
    'coberturas' => ['/rutas/coberturas', 'rutas/Coberturas', ['rutas.cobertura.ver']],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas_campo');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['caja.caja.ver']))->get($url)->assertForbidden();
})->with('pantallas_campo');

it('rinde el componente con el permiso', function (string $url, string $componente, array $permisos) {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, $permisos))->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component($componente)
        ->where('auth.empresa.uuid', $empresa->uuid)
        ->missing('auth.usuario.id')
    );
})->with('pantallas_campo');

it('la efectividad exige ver metas y efectividad del equipo a la vez', function () {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['cobranza.efectividad.ver_equipo']))->get('/cobranza/efectividad')->assertForbidden();
});

it('la cola del día se abre con la cola propia o con la del equipo', function () {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['cobranza.cola.ver_propia']))->get('/cobranza/cola')
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('cobranza/Cola'));
    $this->actingAs(usuarioConPermisos($empresa, ['cobranza.promesa.ver']))->get('/cobranza/cola')->assertForbidden();
});
