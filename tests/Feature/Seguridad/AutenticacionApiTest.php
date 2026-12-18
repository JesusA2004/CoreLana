<?php

use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Seguridad\Acciones\BloquearUsuario;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->otra = Empresa::factory()->create();
    $this->usuario = User::factory()->create(['email' => 'gestor@ejemplo.mx']);
    usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], usuario: $this->usuario);
    $this->dispositivo = ['identificador' => 'android-id-1234567890abcdef', 'plataforma' => 'android', 'nombre' => 'Moto G'];
    $this->login = fn (array $extra = []) => $this->postJson('/api/v1/autenticacion/token', array_merge([
        'correo' => 'gestor@ejemplo.mx', 'contrasena' => 'password', 'dispositivo' => $this->dispositivo,
    ], $extra));
});

it('emite un token ligado a empresa y dispositivo', function () {
    $r = ($this->login)()->assertCreated()
        ->assertJsonPath('data.tipo', 'Bearer')
        ->assertJsonPath('data.empresa.uuid', $this->empresa->uuid)
        ->assertJsonPath('data.usuario.uuid', $this->usuario->uuid)
        ->assertJsonPath('data.dispositivo.estado', 'autorizado');

    $token = DB::table('personal_access_tokens')->first();
    $disp = enEmpresa($this->empresa, fn () => Dispositivo::query()->firstOrFail());

    expect($token->empresa_id)->toBe($this->empresa->id)
        ->and($token->dispositivo_id)->toBe($disp->id)
        ->and($token->expires_at)->not->toBeNull()
        ->and($disp->identificador_hash)->not->toContain('android-id')
        ->and(json_encode($r->json()))->not->toContain('"id"');
});

it('rechaza credenciales inválidas con el sobre de error y limita intentos', function () {
    RateLimiter::clear('api-login:'.sha1('gestor@ejemplo.mx|127.0.0.1'));

    for ($i = 0; $i < 5; $i++) {
        ($this->login)(['contrasena' => 'incorrecta-1'])->assertStatus(401)
            ->assertJsonPath('error.codigo', 'credenciales_invalidas')
            ->assertJsonStructure(['error' => ['codigo', 'mensaje', 'detalles', 'id_correlacion']]);
    }

    ($this->login)()->assertStatus(429)->assertJsonPath('error.codigo', 'demasiados_intentos');
});

it('exige identificar el dispositivo', function () {
    $this->postJson('/api/v1/autenticacion/token', ['correo' => 'gestor@ejemplo.mx', 'contrasena' => 'password'])
        ->assertStatus(422);
});

it('no permite entrar a una empresa sin asignación', function () {
    ($this->login)(['empresa' => $this->otra->uuid])->assertForbidden()->assertJsonPath('error.codigo', 'empresa_no_autorizada');
});

it('con varias empresas exige indicar cuál y lista las disponibles', function () {
    asignarAmbito($this->usuario, $this->otra);

    ($this->login)()->assertStatus(422)->assertJsonPath('error.codigo', 'empresa_requerida')
        ->assertJsonCount(2, 'error.detalles.empresas');

    ($this->login)(['empresa' => $this->otra->uuid])->assertCreated()->assertJsonPath('data.empresa.uuid', $this->otra->uuid);
});

it('un dispositivo de otro usuario no recibe token', function () {
    ($this->login)()->assertCreated();

    $otro = User::factory()->create(['email' => 'otro@ejemplo.mx']);
    asignarAmbito($otro, $this->empresa);

    $this->postJson('/api/v1/autenticacion/token', ['correo' => 'otro@ejemplo.mx', 'contrasena' => 'password', 'dispositivo' => $this->dispositivo])
        ->assertForbidden()->assertJsonPath('error.codigo', 'dispositivo_asignado_a_otro_usuario');
});

it('si la empresa exige autorización, el dispositivo nuevo queda pendiente', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'seguridad.dispositivos.autorizacion_automatica', TipoConfiguracion::Booleano, false);

    ($this->login)()->assertForbidden()->assertJsonPath('error.codigo', 'dispositivo_pendiente_autorizacion');

    expect(enEmpresa($this->empresa, fn () => Dispositivo::query()->firstOrFail()->estado))->toBe(EstadoDispositivo::Pendiente)
        ->and(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('el token da acceso a /yo con empresas, roles, permisos y asignaciones', function () {
    $token = ($this->login)()->json('data.token');
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertOk()
        ->assertJsonPath('data.uuid', $this->usuario->uuid)
        ->assertJsonPath('data.empresa_activa.uuid', $this->empresa->uuid)
        ->assertJsonPath('data.permisos', ['organizacion.sucursal.ver'])
        ->assertJsonPath('data.asignaciones.0.nivel', 'empresa')
        ->assertJsonMissingPath('data.id');
});

it('un token revocado (logout) es rechazado', function () {
    $token = ($this->login)()->json('data.token');
    olvidarAutenticacion();

    $this->withToken($token)->deleteJson('/api/v1/autenticacion/token')->assertNoContent();
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();
});

it('lista y revoca sesiones propias, pero no las de otro usuario', function () {
    usuarioConPermisos($this->empresa, ['seguridad.sesion.ver_propias', 'seguridad.sesion.cerrar_propias'], usuario: $this->usuario);
    $t1 = tokenApi($this->usuario, $this->empresa, 'equipo-uno-1234567890');
    tokenApi($this->usuario, $this->empresa, 'equipo-dos-1234567890');
    olvidarAutenticacion();

    $sesiones = $this->withToken($t1)->getJson('/api/v1/autenticacion/sesiones')->assertOk()->assertJsonCount(2, 'data')->json('data');
    $otra = collect($sesiones)->firstWhere('es_actual', false);

    $this->withToken($t1)->deleteJson('/api/v1/autenticacion/sesiones/'.$otra['uuid'])->assertNoContent();
    expect($this->usuario->tokens()->count())->toBe(1);

    $ajeno = User::factory()->create();
    asignarAmbito($ajeno, $this->empresa);
    tokenApi($ajeno, $this->empresa, 'equipo-ajeno-123456789');
    $uuidAjeno = DB::table('personal_access_tokens')->where('tokenable_id', $ajeno->id)->value('uuid');

    olvidarAutenticacion();
    $this->withToken($t1)->deleteJson('/api/v1/autenticacion/sesiones/'.$uuidAjeno)->assertNotFound();
    expect($ajeno->tokens()->count())->toBe(1);
});

it('revocar o bloquear el dispositivo invalida el token', function () {
    $token = ($this->login)()->json('data.token');
    $disp = enEmpresa($this->empresa, fn () => Dispositivo::query()->firstOrFail());

    // Bloqueo directo en BD (sin pasar por la acción que borra tokens) para probar el middleware.
    DB::table('dispositivos')->where('id', $disp->id)->update(['estado' => 'bloqueado']);
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized()->assertJsonPath('error.codigo', 'dispositivo_no_autorizado');
    expect(DB::table('personal_access_tokens')->count())->toBe(0);
});

it('un usuario bloqueado pierde sus tokens y no puede iniciar sesión', function () {
    $token = ($this->login)()->json('data.token');
    app(BloquearUsuario::class)->ejecutar($this->usuario, 'Baja');
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();
    ($this->login)()->assertUnauthorized()->assertJsonPath('error.codigo', 'credenciales_invalidas');
});

it('un token vencido es rechazado', function () {
    $token = ($this->login)()->json('data.token');
    $this->travel(31)->days();
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertUnauthorized();
});

it('perder la asignación a la empresa invalida el acceso con el token', function () {
    $token = ($this->login)()->json('data.token');
    DB::table('asignaciones_organizacionales')->where('usuario_id', $this->usuario->id)->update(['activa' => false]);
    olvidarAutenticacion();

    $this->withToken($token)->getJson('/api/v1/yo')->assertForbidden()->assertJsonPath('error.codigo', 'empresa_no_autorizada');
});

it('cambia de empresa con el mismo dispositivo y revoca el token anterior', function () {
    asignarAmbito($this->usuario, $this->otra);
    $tokenA = ($this->login)(['empresa' => $this->empresa->uuid])->json('data.token');
    olvidarAutenticacion();
    ($this->login)(['empresa' => $this->otra->uuid])->assertCreated();
    olvidarAutenticacion();

    $nuevo = $this->withToken($tokenA)->postJson('/api/v1/autenticacion/token/empresa', ['empresa' => $this->otra->uuid])
        ->assertCreated()->assertJsonPath('data.empresa.uuid', $this->otra->uuid)->json('data.token');
    olvidarAutenticacion();

    $this->withToken($tokenA)->getJson('/api/v1/yo')->assertUnauthorized();
    olvidarAutenticacion();
    $this->withToken($nuevo)->getJson('/api/v1/yo')->assertOk()->assertJsonPath('data.empresa_activa.uuid', $this->otra->uuid);
});

it('una empresa con suscripción vencida no recibe tokens', function () {
    $plan = DB::table('planes')->insertGetId(['uuid' => (string) Str::uuid7(), 'clave' => 'basico', 'nombre' => 'Básico', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('suscripciones')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'plan_id' => $plan, 'estado' => 'activa',
        'vigente_desde' => now()->subYear(), 'vigente_hasta' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->login)()->assertForbidden()->assertJsonPath('error.codigo', 'suscripcion_inactiva');
});
