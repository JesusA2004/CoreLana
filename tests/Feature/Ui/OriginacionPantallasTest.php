<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas web de Originación y de la bandeja de revisiones: requieren sesión, el permiso de la
 * pantalla y rinden el componente correcto. Cada operación vuelve a autorizar en la API.
 */

dataset('pantallas_originacion', [
    'prospectos' => ['/originacion/prospectos', 'originacion/Prospectos', ['originacion.prospecto.ver']],
    'solicitudes' => ['/originacion/solicitudes', 'originacion/Solicitudes', ['originacion.solicitud.ver']],
    'mesa de control' => ['/originacion/mesa-control', 'originacion/MesaControl', ['originacion.solicitud.ver', 'originacion.solicitud.validar_mesa']],
    'bandeja (propia)' => ['/revisiones', 'revisiones/Bandeja', ['revisiones.bandeja.ver_propia']],
    'bandeja (sucursal)' => ['/revisiones', 'revisiones/Bandeja', ['revisiones.bandeja.ver_sucursal']],
    'bandeja (todas)' => ['/revisiones', 'revisiones/Bandeja', ['revisiones.bandeja.ver_todas']],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas_originacion');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, ['caja.caja.ver']);

    $this->actingAs($usuario)->get($url)->assertForbidden();
})->with('pantallas_originacion');

it('rinde el componente con el permiso', function (string $url, string $componente, array $permisos) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, $permisos);

    $this->actingAs($usuario)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component($componente)
        ->where('auth.empresa.uuid', $empresa->uuid)
        ->missing('auth.usuario.id')
    );
})->with('pantallas_originacion');

it('la mesa de control exige también validar en mesa', function () {
    $empresa = Empresa::factory()->create();

    $this->actingAs(usuarioConPermisos($empresa, ['originacion.solicitud.ver']))
        ->get('/originacion/mesa-control')->assertForbidden();
});

it('la ficha de la solicitud recibe el uuid como prop y exige permiso', function () {
    $empresa = Empresa::factory()->create();
    $uuid = '0190b9c6-1234-7abc-8def-0123456789ab';

    $this->actingAs(usuarioConPermisos($empresa, ['originacion.prospecto.ver']))->get("/originacion/solicitudes/{$uuid}")->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['originacion.solicitud.ver']))->get("/originacion/solicitudes/{$uuid}")
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('originacion/Solicitud')->where('solicitud', $uuid));
});
