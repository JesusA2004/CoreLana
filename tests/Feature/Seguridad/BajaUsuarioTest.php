<?php

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Acciones\DesbloquearUsuario;
use App\Dominios\Seguridad\Escuchas\ConsumirBajaColaborador;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->admin = usuarioConPermisos($this->empresa, ['seguridad.usuario.dar_de_baja', 'seguridad.usuario.reactivar', 'seguridad.asignacion.crear']);
    $this->gestor = User::factory()->create(['email' => 'gestor@ejemplo.mx']);
    usuarioConPermisos($this->empresa, ['seguridad.sesion.ver_propias'], usuario: $this->gestor);
    $this->cabAdmin = fn () => encabezadosApi($this->admin, $this->empresa);
    $this->loginApi = fn (string $identificador) => $this->withoutToken()->postJson('/api/v1/autenticacion/token', [
        'correo' => 'gestor@ejemplo.mx', 'contrasena' => 'password', 'dispositivo' => ['identificador' => $identificador, 'plataforma' => 'android'],
    ]);
});

it('la baja revoca tokens, sesiones web, push y asignaciones, niega el acceso y emite el evento', function () {
    $t1 = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-1234567890');
    $t2 = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-0987654321');
    $idWeb = iniciarSesionWeb($this, 'gestor@ejemplo.mx');
    expect($idWeb)->not->toBeNull();
    enEmpresa($this->empresa, fn () => app(ServicioDispositivosPush::class)->registrar($this->gestor, 'fcm-token-gestor-'.Str::random(20), PlataformaPush::Android, AppMovil::Gestor));
    $cab = ($this->cabAdmin)();
    reiniciarHttp();

    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$this->gestor->uuid}/baja", ['motivo' => 'Renuncia voluntaria'])
        ->assertOk()
        ->assertJsonPath('data.baja_total', true)
        ->assertJsonPath('data.tokens_revocados', 2)
        ->assertJsonPath('data.sesiones_web_eliminadas', 1)
        ->assertJsonPath('data.push_desactivados', 1)
        ->assertJsonPath('data.asignaciones_finalizadas', 1);

    foreach ([$t1, $t2] as $token) {
        reiniciarHttp();
        $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();
    }
    reiniciarHttp();
    $this->withoutToken()->withCredentials()->withCookie(config('session.cookie'), $idWeb)->getJson('/seguridad/sesiones')->assertUnauthorized();

    $usuario = DB::table('users')->where('id', $this->gestor->id)->first();
    expect($usuario->bloqueado_en)->not->toBeNull()
        ->and($usuario->dado_de_baja_en)->not->toBeNull()
        ->and($usuario->motivo_baja)->toBe('Renuncia voluntaria')
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $this->gestor->id)->count())->toBe(0)
        ->and(DB::table('sessions')->where('user_id', $this->gestor->id)->count())->toBe(0)
        ->and(DB::table('historial_sesiones')->where('usuario_id', $this->gestor->id)->where('estado', 'activa')->count())->toBe(0)
        ->and(DB::table('historial_sesiones')->where('usuario_id', $this->gestor->id)->where('motivo_cierre', 'baja_usuario')->count())->toBe(3)
        ->and(DB::table('asignaciones_organizacionales')->where('usuario_id', $this->gestor->id)->where('activa', true)->count())->toBe(0)
        ->and(DB::table('dispositivos_push')->where('usuario_id', $this->gestor->id)->where('activo', true)->count())->toBe(0)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.usuario.dado_de_baja')->count())->toBe(1);

    $evento = DB::table('eventos_outbox')->where('tipo', 'seguridad.usuario_dado_de_baja')->first();
    $carga = json_decode($evento->carga, true);
    expect((int) $evento->empresa_id)->toBe($this->empresa->id)
        ->and($carga)->toMatchArray(['usuario_id' => $this->gestor->id, 'usuario_uuid' => $this->gestor->uuid, 'origen' => 'manual', 'baja_total' => true])
        ->and($carga)->toHaveKeys(['fecha_baja', 'cajas_ids', 'sucursales_ids', 'nodos_ids', 'tokens_revocados']);

    // Inicio de sesión denegado: API (token) y web (Fortify).
    reiniciarHttp();
    ($this->loginApi)('equipo-gestor-1234567890')->assertUnauthorized()->assertJsonPath('error.codigo', 'credenciales_invalidas');
    expect(iniciarSesionWeb($this, 'gestor@ejemplo.mx'))->toBeNull()
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.autenticacion.denegada')->count())->toBe(2);
});

it('un token que sobreviviera a la baja es rechazado por el guard Sanctum (falla cerrado)', function () {
    $token = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-1234567890');
    // Simula un token huérfano: bloqueo directo en BD sin pasar por la acción que borra tokens.
    DB::table('users')->where('id', $this->gestor->id)->update(['dado_de_baja_en' => now()]);
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();
});

it('consume personas.colaborador_dado_de_baja de forma idempotente', function () {
    $token = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-1234567890');
    $evento = new EventoOutbox((string) Str::uuid7(), $this->empresa->id, 'personas.colaborador_dado_de_baja', 'colaborador', 99,
        ['colaborador_uuid' => (string) Str::uuid7(), 'usuario_id' => $this->gestor->id, 'fecha_baja' => '2026-12-11', 'origen' => 'people'], null);

    enEmpresa($this->empresa, fn () => app(ConsumirBajaColaborador::class)->handle($evento));
    enEmpresa($this->empresa, fn () => app(ConsumirBajaColaborador::class)->handle($evento));

    olvidarAutenticacion();
    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();

    $salida = DB::table('eventos_outbox')->where('tipo', 'seguridad.usuario_dado_de_baja')->get();
    expect($salida)->toHaveCount(1)
        ->and(json_decode($salida[0]->carga, true))->toMatchArray(['origen' => 'personas:people', 'evento_origen_uuid' => $evento->uuid])
        ->and(DB::table('eventos_procesados')->where('consumidor', ConsumirBajaColaborador::CONSUMIDOR)->count())->toBe(1)
        ->and(DB::table('users')->where('id', $this->gestor->id)->value('dado_de_baja_en'))->not->toBeNull();

    // Un evento sin usuario (colaborador sin acceso) no falla.
    $sinUsuario = new EventoOutbox((string) Str::uuid7(), $this->empresa->id, 'personas.colaborador_dado_de_baja', 'colaborador', 100, ['usuario_id' => null], null);
    enEmpresa($this->empresa, fn () => app(ConsumirBajaColaborador::class)->handle($sinUsuario));
    expect(DB::table('eventos_outbox')->where('tipo', 'seguridad.usuario_dado_de_baja')->count())->toBe(1);
});

it('la reactivación exige permiso, se audita y no revive sesiones anteriores', function () {
    $viejo = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-1234567890');
    $cab = ($this->cabAdmin)();
    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$this->gestor->uuid}/baja", ['motivo' => 'Baja temporal'])->assertOk();

    // Sin permiso de reactivar → 403.
    $otro = usuarioConPermisos($this->empresa, ['seguridad.usuario.dar_de_baja']);
    $this->withHeaders(encabezadosApi($otro, $this->empresa))->postJson("/api/v1/seguridad/usuarios/{$this->gestor->uuid}/reactivar", ['motivo' => 'Regresa'])->assertForbidden();

    // Desbloquear no sirve para un usuario dado de baja.
    asegurarPermisos(['seguridad.usuario.desbloquear']);
    expect(fn () => enEmpresa($this->empresa, fn () => app(DesbloquearUsuario::class)->ejecutar($this->gestor, User::factory()->create(['es_superadministrador' => true]))))
        ->toThrow(ExcepcionApi::class);

    olvidarAutenticacion();
    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$this->gestor->uuid}/reactivar", ['motivo' => 'Regresa a la empresa'])
        ->assertOk()->assertJsonPath('data.estaba_dado_de_baja', true);
    expect(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.usuario.reactivado')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'seguridad.usuario_reactivado')->count())->toBe(1);

    // Necesita una asignación nueva para volver a entrar; el token viejo sigue muerto.
    asignarAmbito($this->gestor, $this->empresa);
    reiniciarHttp();
    $nuevo = ($this->loginApi)('equipo-gestor-1234567890')->assertCreated()->json('data.token');
    reiniciarHttp();
    $this->withToken($viejo)->getJson('/api/v1/yo')->assertUnauthorized();
    reiniciarHttp();
    $this->withToken($nuevo)->getJson('/api/v1/yo')->assertOk();
    expect(DB::table('historial_sesiones')->where('usuario_id', $this->gestor->id)->where('motivo_cierre', 'baja_usuario')->value('estado'))->toBe('revocada');
});

it('baja parcial: quien trabaja en otra empresa conserva el acceso allí', function () {
    $otra = Empresa::factory()->create();
    asignarAmbito($this->gestor, $otra);
    $tokenA = tokenApi($this->gestor, $this->empresa, 'equipo-gestor-1234567890');
    $tokenB = tokenApi($this->gestor, $otra, 'equipo-gestor-0987654321');

    $this->withHeaders(($this->cabAdmin)())->postJson("/api/v1/seguridad/usuarios/{$this->gestor->uuid}/baja", ['motivo' => 'Cambio de empresa'])
        ->assertOk()->assertJsonPath('data.baja_total', false);

    reiniciarHttp();
    $this->withToken($tokenA)->getJson('/api/v1/yo')->assertUnauthorized();
    reiniciarHttp();
    $this->withToken($tokenB)->getJson('/api/v1/yo')->assertOk();
    expect(DB::table('users')->where('id', $this->gestor->id)->value('dado_de_baja_en'))->toBeNull();
});

it('protecciones: no darse de baja a sí mismo, ni al último administrador, ni a un superadministrador, ni fuera de su empresa', function () {
    sincronizarPermisos();
    app(CrearRolesBaseEmpresa::class)->ejecutar($this->empresa);
    $rolAdmin = DB::table('roles')->where('empresa_id', $this->empresa->id)->where('name', 'administrador_empresa')->value('id');
    $jefe = User::factory()->create();
    asignarAmbito($jefe, $this->empresa, rol: Rol::query()->findOrFail($rolAdmin));
    $cabJefe = encabezadosApi($jefe, $this->empresa);

    $this->withHeaders($cabJefe)->postJson("/api/v1/seguridad/usuarios/{$jefe->uuid}/baja", ['motivo' => 'Autobaja'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'segregacion_funciones');

    // El admin de prueba (con dar_de_baja) no puede dar de baja al único administrador_empresa.
    $this->withHeaders(($this->cabAdmin)())->postJson("/api/v1/seguridad/usuarios/{$jefe->uuid}/baja", ['motivo' => 'Despido'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'ultimo_administrador');

    $super = User::factory()->create(['es_superadministrador' => true]);
    asignarAmbito($super, $this->empresa);
    $this->withHeaders(($this->cabAdmin)())->postJson("/api/v1/seguridad/usuarios/{$super->uuid}/baja", ['motivo' => 'Despido'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'titular_protegido');

    $ajeno = usuarioConPermisos(Empresa::factory()->create(), ['organizacion.sucursal.ver']);
    $this->withHeaders(($this->cabAdmin)())->postJson("/api/v1/seguridad/usuarios/{$ajeno->uuid}/baja", ['motivo' => 'Despido'])->assertNotFound();
});
