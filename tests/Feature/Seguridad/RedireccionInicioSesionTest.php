<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Http\Autenticacion\RespuestaInicioSesion;
use App\Models\User;
use Illuminate\Http\Request;

/*
| Tras iniciar sesión se vuelve a la ruta que se intentaba abrir (url.intended), solo si es local.
*/
beforeEach(function () {
    config(['auth.timebox_duration' => 0]);
    $this->empresa = Empresa::factory()->create();
    $this->usuario = User::factory()->create(['email' => 'beto@ejemplo.mx']);
    usuarioConPermisos($this->empresa, ['creditos.credito.ver'], usuario: $this->usuario);
});

it('el login JSON devuelve la ruta pretendida y el login web redirige a ella', function () {
    $credito = '/creditos/01990000-0000-7000-8000-000000000001?pestana=pagos';
    $this->get($credito)->assertRedirect(route('login'));

    $this->postJson('/login', ['email' => 'beto@ejemplo.mx', 'password' => 'password'])->assertOk()
        ->assertJsonPath('data.redireccion', $credito)->assertJsonPath('data.dos_pasos', false)->assertJsonPath('two_factor', false);
    $this->post('/logout');

    // Sin ruta pretendida: al inicio. Formulario web (Inertia): redirección.
    $this->post('/login', ['email' => 'beto@ejemplo.mx', 'password' => 'password'])->assertRedirect('/dashboard');
});

it('ignora rutas pretendidas externas, protocolo-relativas o de autenticación', function (string $pretendida) {
    $request = Request::create('http://localhost/login', 'POST');
    $request->setLaravelSession($sesion = app('session')->driver());
    $sesion->put('url.intended', $pretendida);

    expect(RespuestaInicioSesion::destino($request))->toBe('/dashboard');
})->with([
    'otro host' => 'https://malicioso.example/creditos',
    'protocolo relativo' => '//malicioso.example/x',
    'barra invertida' => '/\\malicioso.example',
    'javascript' => 'javascript:alert(1)',
    'login' => 'http://localhost/login',
    'api' => '/api/v1/creditos',
]);

it('acepta la URL absoluta del mismo host como ruta local', function () {
    $request = Request::create('http://localhost/login', 'POST');
    $request->setLaravelSession($sesion = app('session')->driver());
    $sesion->put('url.intended', 'http://localhost/caja/sesiones?estado=abierta#lista');

    expect(RespuestaInicioSesion::destino($request))->toBe('/caja/sesiones?estado=abierta#lista');
});
