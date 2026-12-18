<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pantallas web de Personas y Administración (Seguridad): requieren sesión, el permiso de la
 * pantalla y rinden el componente correcto. Cada operación vuelve a autorizar en la API.
 */

dataset('pantallas_administracion', [
    'personas' => ['/personas', 'personas/Indice', 'personas.persona.buscar'],
    'colaboradores' => ['/personas/colaboradores', 'personas/Colaboradores', 'personas.colaborador.ver'],
    'usuarios' => ['/seguridad/usuarios', 'seguridad/Usuarios', 'seguridad.asignacion.ver'],
    'roles' => ['/seguridad/roles', 'seguridad/Roles', 'seguridad.rol.ver'],
    'ámbitos' => ['/seguridad/asignaciones', 'seguridad/Asignaciones', 'seguridad.asignacion.ver'],
    'límites' => ['/seguridad/limites', 'seguridad/Limites', 'seguridad.limite.ver'],
    'delegaciones' => ['/seguridad/delegaciones', 'seguridad/Delegaciones', 'seguridad.delegacion.ver'],
]);

it('manda a iniciar sesión a quien no ha entrado', function (string $url) {
    $this->get($url)->assertRedirect(route('login'));
})->with('pantallas_administracion');

it('niega la pantalla sin el permiso', function (string $url) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, ['caja.caja.ver']);

    $this->actingAs($usuario)->get($url)->assertForbidden();
})->with('pantallas_administracion');

it('rinde el componente con el permiso', function (string $url, string $componente, string $permiso) {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, [$permiso]);

    $this->actingAs($usuario)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component($componente)
        ->where('auth.empresa.uuid', $empresa->uuid)
        ->missing('auth.usuario.id')
    );
})->with('pantallas_administracion');

it('la ficha de la persona recibe el uuid como prop y exige permiso', function () {
    $empresa = Empresa::factory()->create();
    $uuid = '0190b9c6-1234-7abc-8def-0123456789ab';

    $this->actingAs(usuarioConPermisos($empresa, ['personas.persona.buscar']))->get("/personas/{$uuid}")->assertForbidden();
    $this->actingAs(usuarioConPermisos($empresa, ['personas.persona.ver']))->get("/personas/{$uuid}")
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('personas/Mostrar')->where('persona', $uuid));
});
