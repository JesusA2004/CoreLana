<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas web (Inertia): requieren sesión, el permiso de la pantalla y rinden el componente correcto.
 * La autorización real de cada operación vive en la API; aquí solo se prueba la puerta de la pantalla.
 */

dataset('pantallas', [
    'mi caja' => ['/caja', 'caja/MiCaja', 'caja.caja.ver'],
    'recepción' => ['/caja/recepcion', 'caja/Recepcion', 'caja.entrega.ver'],
    'bóvedas' => ['/caja/bovedas', 'caja/Bovedas', 'caja.boveda.ver'],
    'mesa de cobro' => ['/pagos/mesa-cobro', 'pagos/MesaCobro', 'pagos.pago.registrar_caja'],
    'créditos' => ['/creditos', 'creditos/Indice', 'creditos.credito.ver'],
    'mis sesiones' => ['/cuenta/sesiones', 'cuenta/MisSesiones', 'seguridad.sesion.ver_propias'],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, ['creditos.contrato.ver_inexistente_para_prueba']);

    $this->actingAs($usuario)->get($url)->assertForbidden();
})->with('pantallas');

it('rinde el componente con el permiso', function (string $url, string $componente, string $permiso) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, [$permiso]);

    $this->actingAs($usuario)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component($componente)
        ->where('auth.empresa.uuid', $empresa->uuid)
        ->where('auth.permisos', fn ($permisos) => collect($permisos)->contains($permiso))
        ->missing('auth.usuario.id')
    );
})->with('pantallas');

it('la ficha del crédito recibe el uuid como prop y exige permiso', function () {
    $empresa = Empresa::factory()->create();
    $uuid = '0190b9c6-1234-7abc-8def-0123456789ab';

    $this->actingAs(usuarioConPermisos($empresa, ['caja.caja.ver']))->get("/creditos/{$uuid}")->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['creditos.credito.ver']))->get("/creditos/{$uuid}")
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('creditos/Mostrar')->where('credito', $uuid));
});

it('inicio y la raíz llevan al tablero', function () {
    $this->get('/')->assertRedirect('/inicio');

    $empresa = Empresa::factory()->create();
    $this->actingAs(usuarioConPermisos($empresa, []))->get('/inicio')
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('inicio/Tablero'));
});

it('no existe registro abierto ni pantalla de bienvenida', function () {
    $this->get('/register')->assertNotFound();
    expect(file_exists(resource_path('js/pages/Welcome.vue')))->toBeFalse();
});

it('la pantalla de acceso no comparte datos de sesión con invitados', function () {
    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('auth/Login')
        ->where('auth.usuario', null)
        ->where('auth.permisos', [])
    );
});
