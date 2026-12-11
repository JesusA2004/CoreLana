<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

const PERMISOS_PROPIOS = ['seguridad.sesion.ver_propias', 'seguridad.sesion.cerrar_propias', 'seguridad.sesion.eliminar_propias'];

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->usuario = User::factory()->create(['email' => 'ana@ejemplo.mx']);
    usuarioConPermisos($this->empresa, PERMISOS_PROPIOS, usuario: $this->usuario);

    // Token app con datos del dispositivo y user-agent de la app.
    $this->loginApp = function (string $identificador, array $extra = []): array {
        reiniciarHttp();
        $r = $this->withHeader('User-Agent', 'CoreLana/2.3.1 (Android 14; Moto G)')->postJson('/api/v1/autenticacion/token', [
            'correo' => 'ana@ejemplo.mx', 'contrasena' => 'password',
            'dispositivo' => ['identificador' => $identificador, 'plataforma' => 'android', 'nombre' => 'Moto G', 'modelo' => 'XT2345', 'version_app' => '2.3.1', ...$extra],
        ])->assertCreated();
        reiniciarHttp();

        return ['token' => $r->json('data.token'), 'uuid' => $r->json('data.sesion_uuid')];
    };
    // Las solicitudes JSON de prueba solo envían cookies con withCredentials().
    // Un navegador no envía el token Bearer de solicitudes anteriores de la prueba.
    $this->web = fn (string $id) => $this->withoutToken()->withCredentials()->withCookie(config('session.cookie'), $id);
});

it('lista sesiones web y app con dispositivo, navegador, SO, IP enmascarada y la actual', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    expect($idWeb)->not->toBeNull();
    $app = ($this->loginApp)('equipo-ana-1234567890');

    $datos = ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertOk()->assertJsonCount(2, 'data')->json('data');
    $web = collect($datos)->firstWhere('tipo', 'web');
    $movil = collect($datos)->firstWhere('tipo', 'app');

    expect($web['es_actual'])->toBeTrue()
        ->and($web['estado'])->toBe('activa')
        ->and($web['navegador'])->toBe('Chrome 131')
        ->and($web['sistema_operativo'])->toBe('Windows 10/11')
        ->and($web['ip'])->toBe('127.0.*.*')
        ->and($web['dispositivo'])->toBeNull()
        ->and($movil['uuid'])->toBe($app['uuid'])
        ->and($movil['es_actual'])->toBeFalse()
        ->and($movil['dispositivo'])->toMatchArray(['nombre' => 'Moto G', 'modelo' => 'XT2345', 'plataforma' => 'android', 'version_app' => '2.3.1'])
        ->and($movil['navegador'])->toBe('CoreLana 2')
        ->and($movil['sistema_operativo'])->toBe('Android 14')
        ->and($movil['empresa']['uuid'])->toBe($this->empresa->uuid)
        ->and(json_encode($datos))->not->toContain($idWeb)->not->toContain('"id"');

    // Historial durable y minimizado: IP /24, sin user-agent completo.
    $fila = DB::table('historial_sesiones')->where('tipo', 'web')->first();
    expect($fila->ip_minimizada)->toBe('127.0.0.0')->and(DB::table('historial_sesiones')->count())->toBe(2);

    // Desde la app, la sesión actual es el token.
    reiniciarHttp();
    $this->withToken($app['token'])->getJson('/api/v1/seguridad/sesiones')->assertOk()
        ->assertJsonPath('data.0.uuid', $app['uuid'])->assertJsonPath('data.0.es_actual', true);
});

it('cerrar una sesión app la deja sin acceso y queda en el historial como cerrada', function () {
    $a = ($this->loginApp)('equipo-uno-1234567890');
    $b = ($this->loginApp)('equipo-dos-1234567890');

    $this->withToken($a['token'])->postJson("/api/v1/seguridad/sesiones/{$b['uuid']}/cerrar")->assertNoContent();
    reiniciarHttp();

    $this->withToken($b['token'])->getJson('/api/v1/yo')->assertUnauthorized();
    reiniciarHttp();
    $cerrada = collect($this->withToken($a['token'])->getJson('/api/v1/seguridad/sesiones?estado=cerradas')->assertOk()->json('data'))->first();

    expect($cerrada['uuid'])->toBe($b['uuid'])
        ->and($cerrada['estado'])->toBe('cerrada')
        ->and($cerrada['motivo'])->toBe('cerrada_por_usuario')
        ->and($cerrada['cerrada_por']['uuid'])->toBe($this->usuario->uuid)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.sesion.cerrada')->count())->toBe(1);

    // Cerrar de nuevo una sesión ya cerrada → 409.
    reiniciarHttp();
    $this->withToken($a['token'])->postJson("/api/v1/seguridad/sesiones/{$b['uuid']}/cerrar")->assertStatus(409)->assertJsonPath('error.codigo', 'sesion_no_activa');
});

it('cerrar la sesión web desde la app invalida la cookie y el «recordarme»', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    $app = ($this->loginApp)('equipo-uno-1234567890');
    $recordarme = DB::table('users')->where('id', $this->usuario->id)->value('remember_token');
    $uuidWeb = DB::table('historial_sesiones')->where('tipo', 'web')->value('uuid');

    ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertOk();
    reiniciarHttp();

    $this->withToken($app['token'])->postJson("/api/v1/seguridad/sesiones/{$uuidWeb}/cerrar")->assertNoContent();
    reiniciarHttp();

    ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertUnauthorized();
    expect(DB::table('sessions')->where('user_id', $this->usuario->id)->count())->toBe(0)
        ->and(DB::table('users')->where('id', $this->usuario->id)->value('remember_token'))->not->toBe($recordarme);
});

it('cierra la sesión web actual desde el navegador (logout efectivo)', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    $uuidWeb = DB::table('historial_sesiones')->where('tipo', 'web')->value('uuid');

    ($this->web)($idWeb)->postJson("/seguridad/sesiones/{$uuidWeb}/cerrar")->assertNoContent();
    reiniciarHttp();

    ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertUnauthorized();
    expect(DB::table('historial_sesiones')->where('uuid', $uuidWeb)->value('estado'))->toBe('cerrada');
});

it('cierra todas excepto la actual y después todas', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    $a = ($this->loginApp)('equipo-uno-1234567890');
    $b = ($this->loginApp)('equipo-dos-1234567890');

    $this->withToken($a['token'])->postJson('/api/v1/seguridad/sesiones/cerrar-todas', ['excepto_actual' => true])
        ->assertOk()->assertJsonPath('data.sesiones_cerradas', 2);
    reiniciarHttp();

    $this->withToken($b['token'])->getJson('/api/v1/yo')->assertUnauthorized();
    reiniciarHttp();
    ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertUnauthorized();
    reiniciarHttp();
    $this->withToken($a['token'])->getJson('/api/v1/yo')->assertOk();
    reiniciarHttp();

    $this->withToken($a['token'])->postJson('/api/v1/seguridad/sesiones/cerrar-todas', ['excepto_actual' => false])->assertOk()->assertJsonPath('data.sesiones_cerradas', 1);
    reiniciarHttp();
    $this->withToken($a['token'])->getJson('/api/v1/yo')->assertUnauthorized();
    expect(DB::table('historial_sesiones')->where('estado', 'activa')->count())->toBe(0);
});

it('solo elimina registros de sesiones cerradas', function () {
    $a = ($this->loginApp)('equipo-uno-1234567890');
    $b = ($this->loginApp)('equipo-dos-1234567890');

    $this->withToken($a['token'])->deleteJson("/api/v1/seguridad/sesiones/{$b['uuid']}")->assertStatus(409)->assertJsonPath('error.codigo', 'sesion_activa');
    reiniciarHttp();
    $this->withToken($a['token'])->postJson("/api/v1/seguridad/sesiones/{$b['uuid']}/cerrar")->assertNoContent();
    reiniciarHttp();
    $this->withToken($a['token'])->deleteJson("/api/v1/seguridad/sesiones/{$b['uuid']}")->assertNoContent();

    expect(DB::table('historial_sesiones')->where('uuid', $b['uuid'])->exists())->toBeFalse()
        ->and(DB::table('historial_sesiones')->where('uuid', $a['uuid'])->value('estado'))->toBe('activa')
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.sesion.registro_eliminado')->count())->toBe(1);

    // Eliminar todas las cerradas no toca las activas.
    $c = ($this->loginApp)('equipo-tres-1234567890');
    $this->withToken($a['token'])->postJson("/api/v1/seguridad/sesiones/{$c['uuid']}/cerrar")->assertNoContent();
    reiniciarHttp();
    $this->withToken($a['token'])->deleteJson('/api/v1/seguridad/sesiones')->assertOk()->assertJsonPath('data.registros_eliminados', 1);
    expect(DB::table('historial_sesiones')->pluck('uuid')->all())->toBe([$a['uuid']]);
});

it('cada acción propia exige su permiso', function () {
    $sinPermisos = User::factory()->create(['email' => 'sin@ejemplo.mx']);
    usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], usuario: $sinPermisos);
    $cabeceras = encabezadosApi($sinPermisos, $this->empresa);
    $uuid = DB::table('personal_access_tokens')->where('tokenable_id', $sinPermisos->id)->value('uuid');

    $this->withHeaders($cabeceras)->getJson('/api/v1/seguridad/sesiones')->assertForbidden()->assertJsonPath('error.codigo', 'sin_permiso');
    $this->withHeaders($cabeceras)->postJson("/api/v1/seguridad/sesiones/{$uuid}/cerrar")->assertForbidden();
    $this->withHeaders($cabeceras)->deleteJson('/api/v1/seguridad/sesiones')->assertForbidden();
});

it('un administrador ve y cierra sesiones de usuarios de su ámbito, no fuera de él', function () {
    $sucA = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
    $sucB = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
    $admin = usuarioConPermisos($this->empresa, ['seguridad.sesion.ver_todas', 'seguridad.sesion.cerrar_todas'], $sucA);
    $x = usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], $sucA);
    $y = usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], $sucB);
    $tokenX = tokenApi($x, $this->empresa, 'equipo-x-12345678901');
    tokenApi($y, $this->empresa, 'equipo-y-12345678901');
    $cab = encabezadosApi($admin, $this->empresa);

    $sesiones = $this->withHeaders($cab)->getJson("/api/v1/seguridad/usuarios/{$x->uuid}/sesiones")->assertOk()->assertJsonCount(1, 'data')->json('data');
    $this->withHeaders($cab)->getJson("/api/v1/seguridad/usuarios/{$y->uuid}/sesiones")->assertForbidden()->assertJsonPath('error.codigo', 'fuera_de_ambito');

    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$x->uuid}/sesiones/{$sesiones[0]['uuid']}/cerrar")->assertNoContent();
    reiniciarHttp();
    $this->withToken($tokenX)->getJson('/api/v1/yo')->assertUnauthorized();

    $fila = DB::table('historial_sesiones')->where('uuid', $sesiones[0]['uuid'])->first();
    expect($fila->estado)->toBe('revocada')->and($fila->motivo_cierre)->toBe('revocada_por_administrador')->and((int) $fila->cerrada_por)->toBe($admin->id);

    // Sin eliminar_todas no puede borrar el registro; con el permiso, sí.
    reiniciarHttp();
    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/usuarios/{$x->uuid}/sesiones/{$sesiones[0]['uuid']}")->assertForbidden();
    $borrador = usuarioConPermisos($this->empresa, ['seguridad.sesion.eliminar_todas']);
    $this->withHeaders(encabezadosApi($borrador, $this->empresa))->deleteJson("/api/v1/seguridad/usuarios/{$x->uuid}/sesiones/{$sesiones[0]['uuid']}")->assertNoContent();
});

it('el usuario sin ver_todas ve IPs enmascaradas; el administrador las ve completas', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    ($this->web)($idWeb)->getJson('/seguridad/sesiones')->assertOk()->assertJsonPath('data.0.ip', '127.0.*.*');
    reiniciarHttp();

    $admin = usuarioConPermisos($this->empresa, ['seguridad.sesion.ver_todas']);
    $this->withHeaders(encabezadosApi($admin, $this->empresa))->getJson("/api/v1/seguridad/usuarios/{$this->usuario->uuid}/sesiones")
        ->assertOk()->assertJsonPath('data.0.ip', '127.0.0.1');
});

it('aislamiento multiempresa: el administrador de otra empresa no ve al usuario y solo ve tokens de su empresa', function () {
    $otra = Empresa::factory()->create();
    $adminOtra = usuarioConPermisos($otra, ['seguridad.sesion.ver_todas']);
    ($this->loginApp)('equipo-uno-1234567890');

    $this->withHeaders(encabezadosApi($adminOtra, $otra))->getJson("/api/v1/seguridad/usuarios/{$this->usuario->uuid}/sesiones")->assertNotFound();

    // El usuario también trabaja en la otra empresa: el admin de ella solo ve el token de su empresa.
    asignarAmbito($this->usuario, $otra);
    reiniciarHttp();
    $r = $this->withHeader('User-Agent', 'CoreLana/2.3.1')->postJson('/api/v1/autenticacion/token', [
        'correo' => 'ana@ejemplo.mx', 'contrasena' => 'password', 'empresa' => $otra->uuid,
        'dispositivo' => ['identificador' => 'equipo-tres-1234567890', 'plataforma' => 'ios'],
    ])->assertCreated();
    reiniciarHttp();

    $datos = $this->withHeaders(encabezadosApi($adminOtra, $otra))->getJson("/api/v1/seguridad/usuarios/{$this->usuario->uuid}/sesiones")->assertOk()->json('data');
    expect(collect($datos)->pluck('uuid')->all())->toBe([$r->json('data.sesion_uuid')]);
});

it('el logout web registra la sesión como cerrada y un token vencido aparece expirado', function () {
    $idWeb = iniciarSesionWeb($this, 'ana@ejemplo.mx');
    ($this->web)($idWeb)->post('/logout')->assertRedirect();
    reiniciarHttp();
    expect(DB::table('historial_sesiones')->where('tipo', 'web')->first())
        ->estado->toBe('cerrada')->motivo_cierre->toBe('cierre_de_sesion');

    $a = ($this->loginApp)('equipo-uno-1234567890');
    $this->travel(31)->days();
    $b = ($this->loginApp)('equipo-dos-1234567890');

    $datos = collect($this->withToken($b['token'])->getJson('/api/v1/seguridad/sesiones')->assertOk()->json('data'));
    expect($datos->firstWhere('uuid', $a['uuid'])['estado'])->toBe('expirada')
        ->and($datos->firstWhere('uuid', $b['uuid'])['estado'])->toBe('activa');
});

it('pagina por cursor sin repetir registros', function () {
    foreach (range(1, 5) as $i) {
        ($this->loginApp)("equipo-{$i}-1234567890abc");
    }
    $actual = ($this->loginApp)('equipo-final-1234567890');

    $p1 = $this->withToken($actual['token'])->getJson('/api/v1/seguridad/sesiones?por_pagina=4')->assertOk()->assertJsonCount(4, 'data');
    reiniciarHttp();
    $p2 = $this->withToken($actual['token'])->getJson('/api/v1/seguridad/sesiones?por_pagina=4&cursor='.$p1->json('meta.siguiente_cursor'))->assertOk()->assertJsonCount(2, 'data');

    expect(array_intersect($p1->json('data.*.uuid'), $p2->json('data.*.uuid')))->toBe([]);
});
