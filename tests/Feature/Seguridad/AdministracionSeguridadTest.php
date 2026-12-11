<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Escuchas\AsignarRolClienteRegistrado;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
});

/** Usuario con el rol base administrador_empresa (asignación de nivel empresa con ese rol). */
function administradorEmpresa(Empresa $empresa): User
{
    $usuario = User::factory()->create();
    asignarAmbito($usuario, $empresa, rol: Rol::query()->where('empresa_id', $empresa->id)->where('name', 'administrador_empresa')->firstOrFail());

    return $usuario;
}

it('crea roles personalizados solo con permisos propios (anti-escalamiento) y los edita/elimina', function () {
    $actor = usuarioConPermisos($this->empresa, ['seguridad.rol.crear', 'seguridad.rol.editar', 'seguridad.rol.eliminar', 'seguridad.rol.ver', 'caja.caja.ver', 'caja.sesion.ver']);
    asegurarPermisos(['caja.sesion.abrir']);
    $cab = encabezadosApi($actor, $this->empresa);

    $this->withHeaders($cab)->postJson('/api/v1/seguridad/roles', ['nombre' => 'cajero_lectura', 'permisos' => ['caja.caja.ver', 'caja.sesion.abrir']])
        ->assertForbidden()->assertJsonPath('error.codigo', 'escalamiento_privilegios');

    $this->withHeaders($cab)->postJson('/api/v1/seguridad/roles', ['nombre' => 'cajero_lectura', 'descripcion' => 'Solo lectura', 'permisos' => ['caja.caja.ver']])
        ->assertCreated()->assertJsonPath('data.permisos', ['caja.caja.ver'])->assertJsonPath('data.es_base', false);
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/roles', ['nombre' => 'cajero_lectura', 'permisos' => ['caja.caja.ver']])->assertStatus(409);

    $this->withHeaders($cab)->putJson('/api/v1/seguridad/roles/cajero_lectura', ['permisos' => ['caja.caja.ver', 'caja.sesion.ver']])
        ->assertOk()->assertJsonPath('data.permisos', ['caja.caja.ver', 'caja.sesion.ver']);
    $this->withHeaders($cab)->putJson('/api/v1/seguridad/roles/cajero_lectura', ['permisos' => ['caja.sesion.abrir']])->assertForbidden();
    $this->withHeaders($cab)->getJson('/api/v1/seguridad/roles')->assertOk()->assertJsonFragment(['nombre' => 'cajero_lectura', 'total_permisos' => 2]);

    $this->withHeaders($cab)->deleteJson('/api/v1/seguridad/roles/cajero_lectura')->assertNoContent();
    expect(DB::table('roles')->where('empresa_id', $this->empresa->id)->where('name', 'cajero_lectura')->exists())->toBeFalse()
        ->and(DB::table('bitacoras_auditoria')->whereIn('accion', ['seguridad.rol.creado', 'seguridad.rol.editado', 'seguridad.rol.eliminado'])->count())->toBe(3);
});

it('no modifica administrador_empresa ni roles más privilegiados; no elimina roles base', function () {
    sincronizarPermisos();
    app(CrearRolesBaseEmpresa::class)->ejecutar($this->empresa);
    $actor = usuarioConPermisos($this->empresa, ['seguridad.rol.editar', 'seguridad.rol.eliminar', 'caja.caja.ver']);
    $cab = encabezadosApi($actor, $this->empresa);

    $this->withHeaders($cab)->putJson('/api/v1/seguridad/roles/administrador_empresa', ['descripcion' => 'x'])->assertForbidden()->assertJsonPath('error.codigo', 'rol_protegido');
    $this->withHeaders($cab)->putJson('/api/v1/seguridad/roles/cajero', ['descripcion' => 'x'])->assertForbidden()->assertJsonPath('error.codigo', 'escalamiento_privilegios');

    $admin = administradorEmpresa($this->empresa);
    $this->withHeaders(encabezadosApi($admin, $this->empresa))->deleteJson('/api/v1/seguridad/roles/cajero')->assertStatus(409)->assertJsonPath('error.codigo', 'rol_base');
});

it('asigna y retira roles: no a sí mismo, no roles más privilegiados, protege al último administrador', function () {
    sincronizarPermisos();
    app(CrearRolesBaseEmpresa::class)->ejecutar($this->empresa);
    $admin = administradorEmpresa($this->empresa);
    $cab = encabezadosApi($admin, $this->empresa);
    $empleado = usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver']);

    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$empleado->uuid}/roles", ['rol' => 'auditor'])->assertCreated();
    $this->withHeaders($cab)->getJson("/api/v1/seguridad/usuarios/{$empleado->uuid}/roles")->assertOk()->assertJsonFragment(['auditor']);
    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$admin->uuid}/roles", ['rol' => 'auditor'])->assertForbidden()->assertJsonPath('error.codigo', 'segregacion_funciones');

    // Un gerente con permiso de asignar no puede otorgar administrador_empresa (más permisos que él).
    $gerente = usuarioConPermisos($this->empresa, ['seguridad.rol.asignar', 'seguridad.rol.retirar', 'organizacion.sucursal.ver']);
    $this->withHeaders(encabezadosApi($gerente, $this->empresa))->postJson("/api/v1/seguridad/usuarios/{$empleado->uuid}/roles", ['rol' => 'administrador_empresa'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'escalamiento_privilegios');

    // Último administrador: nadie le retira el rol (spatie, puesto por su asignación) mientras sea el único.
    olvidarAutenticacion();
    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/usuarios/{$admin->uuid}/roles/administrador_empresa")->assertStatus(409)->assertJsonPath('error.codigo', 'ultimo_administrador');

    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/usuarios/{$empleado->uuid}/roles/auditor")->assertNoContent();
    expect(DB::table('bitacoras_auditoria')->whereIn('accion', ['seguridad.rol.asignado', 'seguridad.rol.retirado'])->count())->toBe(2);
});

it('nadie que no sea superadministrador administra a un superadministrador', function () {
    sincronizarPermisos();
    app(CrearRolesBaseEmpresa::class)->ejecutar($this->empresa);
    $admin = administradorEmpresa($this->empresa);
    $super = User::factory()->create(['es_superadministrador' => true]);
    asignarAmbito($super, $this->empresa);
    $cab = encabezadosApi($admin, $this->empresa);

    $this->withHeaders($cab)->postJson("/api/v1/seguridad/usuarios/{$super->uuid}/roles", ['rol' => 'auditor'])->assertForbidden()->assertJsonPath('error.codigo', 'titular_protegido');
    $this->withHeaders($cab)->getJson("/api/v1/seguridad/usuarios/{$super->uuid}/sesiones")->assertForbidden();
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/asignaciones', ['usuario' => $super->uuid, 'nivel' => 'empresa'])->assertForbidden();
});

it('administra asignaciones organizacionales con permiso, ámbito y anti-escalamiento', function () {
    $sucA = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
    $sucB = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
    $gerente = usuarioConPermisos($this->empresa, ['seguridad.asignacion.ver', 'seguridad.asignacion.crear', 'seguridad.asignacion.editar', 'seguridad.asignacion.revocar', 'caja.caja.ver'], $sucA);
    $rolLectura = crearRolConPermisos($this->empresa, ['caja.caja.ver'], 'lectura_caja');
    crearRolConPermisos($this->empresa, ['caja.caja.ver', 'caja.sesion.abrir'], 'operador_caja');
    $nuevo = User::factory()->create();
    $cab = encabezadosApi($gerente, $this->empresa);

    $uuid = $this->withHeaders($cab)->postJson('/api/v1/seguridad/asignaciones', ['usuario' => $nuevo->uuid, 'nivel' => 'sucursal', 'unidad' => $sucA->uuid, 'rol' => 'lectura_caja'])
        ->assertCreated()->assertJsonPath('data.rol', 'lectura_caja')->json('data.uuid');

    $this->withHeaders($cab)->postJson('/api/v1/seguridad/asignaciones', ['usuario' => $nuevo->uuid, 'nivel' => 'sucursal', 'unidad' => $sucB->uuid, 'rol' => 'lectura_caja'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'fuera_de_ambito');
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/asignaciones', ['usuario' => $nuevo->uuid, 'nivel' => 'sucursal', 'unidad' => $sucA->uuid, 'rol' => 'operador_caja'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'escalamiento_privilegios');
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/asignaciones', ['usuario' => $gerente->uuid, 'nivel' => 'sucursal', 'unidad' => $sucA->uuid])
        ->assertForbidden()->assertJsonPath('error.codigo', 'segregacion_funciones');

    $this->withHeaders($cab)->getJson("/api/v1/seguridad/asignaciones?usuario={$nuevo->uuid}")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sucursal_uuid', $sucA->uuid);

    $hasta = now()->addMonth()->startOfSecond()->toIso8601String();
    $this->withHeaders($cab)->patchJson("/api/v1/seguridad/asignaciones/{$uuid}", ['vigente_hasta' => $hasta])->assertOk();
    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/asignaciones/{$uuid}")->assertNoContent();
    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/asignaciones/{$uuid}")->assertStatus(409);

    expect(DB::table('asignaciones_organizacionales')->where('uuid', $uuid)->value('activa'))->toBeFalse()
        ->and(DB::table('model_has_roles')->where('model_id', $nuevo->id)->where('role_id', $rolLectura->id)->exists())->toBeFalse()
        ->and(DB::table('bitacoras_auditoria')->whereIn('accion', ['seguridad.asignacion.creada', 'seguridad.asignacion.editada', 'seguridad.asignacion.revocada'])->count())->toBeGreaterThanOrEqual(3);
});

it('protege al último administrador al revocar su asignación', function () {
    sincronizarPermisos();
    app(CrearRolesBaseEmpresa::class)->ejecutar($this->empresa);
    $admin = administradorEmpresa($this->empresa);
    $uuid = DB::table('asignaciones_organizacionales')->where('usuario_id', $admin->id)->value('uuid');

    $this->withHeaders(encabezadosApi($admin, $this->empresa))->deleteJson("/api/v1/seguridad/asignaciones/{$uuid}")
        ->assertStatus(409)->assertJsonPath('error.codigo', 'ultimo_administrador');

    $segundo = administradorEmpresa($this->empresa);
    $this->withHeaders(encabezadosApi($segundo, $this->empresa))->deleteJson("/api/v1/seguridad/asignaciones/{$uuid}")->assertNoContent();
});

it('administra límites por monto sin otorgar más de lo que el actor puede autorizar', function () {
    asegurarPermisos(['prueba.gasto.autorizar'], ['por_monto' => true]);
    $actor = usuarioConPermisos($this->empresa, ['seguridad.limite.ver', 'seguridad.limite.crear', 'seguridad.limite.editar', 'seguridad.limite.eliminar', 'prueba.gasto.autorizar']);
    $rolActor = Rol::query()->findOrFail(DB::table('asignaciones_organizacionales')->where('usuario_id', $actor->id)->value('role_id'));
    enEmpresa($this->empresa, fn () => app(ConfigurarLimiteAutorizacion::class)->ejecutar('prueba.gasto.autorizar', BigDecimal::of('1000.00'), $rolActor));
    crearRolConPermisos($this->empresa, ['prueba.gasto.autorizar'], 'autorizador_menor');
    $cab = encabezadosApi($actor, $this->empresa);

    $this->withHeaders($cab)->postJson('/api/v1/seguridad/limites', ['permiso' => 'prueba.gasto.autorizar', 'monto_maximo' => '5000.00', 'rol' => 'autorizador_menor'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'escalamiento_privilegios');
    $uuid = $this->withHeaders($cab)->postJson('/api/v1/seguridad/limites', ['permiso' => 'prueba.gasto.autorizar', 'monto_maximo' => '800.50', 'rol' => 'autorizador_menor'])
        ->assertCreated()->assertJsonPath('data.monto_maximo', '800.50')->json('data.uuid');
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/limites', ['permiso' => 'prueba.gasto.autorizar', 'monto_maximo' => '10.00', 'usuario' => $actor->uuid])
        ->assertForbidden()->assertJsonPath('error.codigo', 'segregacion_funciones');

    $nuevo = $this->withHeaders($cab)->putJson("/api/v1/seguridad/limites/{$uuid}", ['monto_maximo' => '900'])->assertOk()->assertJsonPath('data.monto_maximo', '900.00')->json('data.uuid');
    $this->withHeaders($cab)->getJson('/api/v1/seguridad/limites')->assertOk()->assertJsonFragment(['rol' => 'autorizador_menor', 'monto_maximo' => '900.00']);
    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/limites/{$nuevo}")->assertNoContent();
    expect(DB::table('limites_autorizacion')->where('uuid', $nuevo)->value('activo'))->toBeFalse();
});

it('administra delegaciones: solo permisos propios, listar y revocar', function () {
    $delegante = usuarioConPermisos($this->empresa, ['seguridad.delegacion.crear', 'seguridad.delegacion.ver', 'caja.caja.ver']);
    $delegado = usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver']);
    asegurarPermisos(['caja.sesion.abrir']);
    $cab = encabezadosApi($delegante, $this->empresa);
    $hasta = now()->addDays(5)->toIso8601String();

    $this->withHeaders($cab)->postJson('/api/v1/seguridad/delegaciones', ['delegado' => $delegado->uuid, 'permisos' => ['caja.sesion.abrir'], 'vigente_hasta' => $hasta, 'motivo' => 'Vacaciones'])
        ->assertForbidden();
    $uuid = $this->withHeaders($cab)->postJson('/api/v1/seguridad/delegaciones', ['delegado' => $delegado->uuid, 'permisos' => ['caja.caja.ver'], 'vigente_hasta' => $hasta, 'motivo' => 'Vacaciones'])
        ->assertCreated()->json('data.uuid');
    $this->withHeaders($cab)->getJson('/api/v1/seguridad/delegaciones')->assertOk()->assertJsonPath('data.0.permisos', ['caja.caja.ver']);

    $this->withHeaders($cab)->deleteJson("/api/v1/seguridad/delegaciones/{$uuid}")->assertNoContent();
    expect(DB::table('delegaciones')->where('uuid', $uuid)->value('revocada_en'))->not->toBeNull();
});

it('cada endpoint de administración exige su permiso', function () {
    $sin = usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver']);
    $cab = encabezadosApi($sin, $this->empresa);

    foreach (['/api/v1/seguridad/roles', '/api/v1/seguridad/permisos', '/api/v1/seguridad/asignaciones', '/api/v1/seguridad/limites', '/api/v1/seguridad/delegaciones'] as $ruta) {
        $this->withHeaders($cab)->getJson($ruta)->assertForbidden();
    }
    $this->withHeaders($cab)->postJson('/api/v1/seguridad/roles', ['nombre' => 'x_rol', 'permisos' => ['organizacion.sucursal.ver']])->assertForbidden();
});

it('consume personas.cliente_registrado_en_app y asigna el rol cliente en la empresa (idempotente)', function () {
    sincronizarPermisos();
    $persona = enEmpresa($this->empresa, fn () => Persona::factory()->create());
    $cliente = User::factory()->create();
    DB::table('users')->where('id', $cliente->id)->update(['tipo_usuario' => 'cliente', 'persona_id' => $persona->id, 'empresa_id' => $this->empresa->id]);
    $evento = new EventoOutbox((string) Str::uuid7(), $this->empresa->id, 'personas.cliente_registrado_en_app', 'usuario', $cliente->id,
        ['usuario_id' => $cliente->id, 'persona_uuid' => $persona->uuid, 'cliente_uuid' => (string) Str::uuid7(), 'rol' => 'cliente'], null);

    enEmpresa($this->empresa, fn () => app(AsignarRolClienteRegistrado::class)->handle($evento));
    enEmpresa($this->empresa, fn () => app(AsignarRolClienteRegistrado::class)->handle($evento));

    $rol = DB::table('roles')->where('empresa_id', $this->empresa->id)->where('name', 'cliente')->value('id');
    expect($rol)->not->toBeNull()
        ->and(DB::table('model_has_roles')->where('model_id', $cliente->id)->where('empresa_id', $this->empresa->id)->pluck('role_id')->all())->toBe([$rol])
        ->and(DB::table('eventos_procesados')->where('consumidor', AsignarRolClienteRegistrado::CONSUMIDOR)->count())->toBe(1);

    // El cliente ya puede ver sus propias sesiones (autoservicio del rol cliente).
    $this->withHeaders(encabezadosApi($cliente, $this->empresa))->getJson('/api/v1/seguridad/sesiones')->assertOk();
});
