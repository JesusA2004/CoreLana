<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas web de Reportes y Gastos: requieren sesión y el permiso de la pantalla, y rinden el
 * componente correcto. Las operaciones (solicitar, cerrar corte, pagar…) se autorizan en la API.
 */

dataset('pantallas_reportes_gastos', [
    'reportes' => ['/reportes', 'reportes/Indice', 'reportes.solicitud.ver_propias'],
    'cortes' => ['/reportes/cortes', 'reportes/Cortes', 'reportes.corte.ver'],
    'gastos' => ['/gastos', 'gastos/Indice', 'gastos.gasto.ver'],
    'resumen de gastos' => ['/gastos/resumen', 'gastos/Resumen', 'gastos.reporte.ver'],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas_reportes_gastos');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, ['caja.caja.ver']);

    $this->actingAs($usuario)->get($url)->assertForbidden();
})->with('pantallas_reportes_gastos');

it('rinde el componente con el permiso', function (string $url, string $componente, string $permiso) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, [$permiso]);

    $this->actingAs($usuario)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component($componente)
        ->where('auth.empresa.uuid', $empresa->uuid)
        ->where('auth.permisos', fn ($permisos) => collect($permisos)->contains($permiso))
    );
})->with('pantallas_reportes_gastos');

it('el permiso de gastos no abre los cortes ni el de reportes abre gastos', function () {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['gastos.gasto.ver']))->get('/reportes/cortes')->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['reportes.solicitud.ver_propias']))->get('/gastos/resumen')->assertForbidden();
});
