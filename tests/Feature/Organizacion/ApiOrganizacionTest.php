<?php

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\HistorialAsignacionNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    sincronizarPermisos();
    $this->a = Empresa::factory()->create();
    $this->b = Empresa::factory()->create();

    enEmpresa($this->a, function () {
        $this->r1 = Region::factory()->create();
        $this->r2 = Region::factory()->create();
        $this->z1 = Zona::factory()->create(['region_id' => $this->r1->id]);
        $this->s1 = Sucursal::factory()->enZona($this->z1)->create();
        $this->s2 = Sucursal::factory()->create(['region_id' => $this->r2->id]);
        $this->tipo = TipoNodo::query()->create(['clave' => 'fijo', 'nombre' => 'Fijo', 'tipo_base' => 'fijo']);
    });
    enEmpresa($this->b, function () {
        $this->sB = Sucursal::factory()->create();
        $this->rB = Region::factory()->create();
    });

    $todos = DB::table('permissions')->where('name', 'like', 'organizacion.%')->pluck('name')->all();
    $this->admin = usuarioConPermisos($this->a, $todos);
    $this->adminB = usuarioConPermisos($this->b, $todos);
    $this->comoA = fn (?User $u = null) => $this->withHeaders(encabezadosApi($u ?? $this->admin, $this->a));
});

it('crea, consulta, edita y desactiva regiones con auditoría', function () {
    $uuid = ($this->comoA)()->postJson('/api/v1/organizacion/regiones', ['clave' => 'NORTE', 'nombre' => 'Norte'])
        ->assertCreated()->assertJsonPath('data.clave', 'NORTE')->assertJsonMissingPath('data.id')->json('data.uuid');

    ($this->comoA)()->postJson('/api/v1/organizacion/regiones', ['clave' => 'NORTE', 'nombre' => 'Otra'])->assertStatus(422);

    ($this->comoA)()->patchJson("/api/v1/organizacion/regiones/{$uuid}", ['nombre' => 'Norte Grande'])
        ->assertOk()->assertJsonPath('data.nombre', 'Norte Grande');

    ($this->comoA)()->postJson("/api/v1/organizacion/regiones/{$uuid}/estado", ['estado' => 'inactiva'])
        ->assertOk()->assertJsonPath('data.estado', 'inactiva');

    expect(DB::table('bitacoras_auditoria')->where('empresa_id', $this->a->id)->where('accion', 'like', 'organizacion.region.%')->count())->toBe(3);
});

it('no desactiva una región con zonas activas', function () {
    ($this->comoA)()->postJson("/api/v1/organizacion/regiones/{$this->r1->uuid}/estado", ['estado' => 'inactiva'])->assertStatus(422);
});

it('aísla empresas: no ve ni modifica recursos de otra por uuid', function () {
    ($this->comoA)()->getJson("/api/v1/organizacion/sucursales/{$this->sB->uuid}")->assertNotFound();
    ($this->comoA)()->patchJson("/api/v1/organizacion/sucursales/{$this->sB->uuid}", ['nombre' => 'hackeada'])->assertNotFound();
    ($this->comoA)()->postJson("/api/v1/organizacion/regiones/{$this->rB->uuid}/estado", ['estado' => 'inactiva'])->assertNotFound();
    ($this->comoA)()->postJson('/api/v1/organizacion/nodos', ['codigo' => 'X1', 'nombre' => 'X', 'sucursal' => $this->sB->uuid, 'tipo_nodo' => $this->tipo->uuid])
        ->assertStatus(422);

    $lista = ($this->comoA)()->getJson('/api/v1/organizacion/sucursales')->assertOk()->json('data.*.uuid');
    expect($lista)->toContain($this->s1->uuid)->not->toContain($this->sB->uuid);

    expect(enEmpresa($this->b, fn () => Sucursal::query()->findOrFail($this->sB->id)->nombre))->not->toBe('hackeada');
});

it('un token de la empresa A no sirve para operar en B aunque el usuario tenga acceso a ambas', function () {
    asignarAmbito($this->admin, $this->b);
    ($this->comoA)()->getJson("/api/v1/organizacion/sucursales/{$this->sB->uuid}")->assertNotFound();
});

it('exige el permiso de cada acción', function () {
    $lector = usuarioConPermisos($this->a, ['organizacion.sucursal.ver']);

    ($this->comoA)($lector)->getJson('/api/v1/organizacion/sucursales')->assertOk();
    olvidarAutenticacion();
    ($this->comoA)($lector)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S9', 'nombre' => 'Nueva'])->assertForbidden();
    olvidarAutenticacion();
    ($this->comoA)($lector)->patchJson("/api/v1/organizacion/sucursales/{$this->s1->uuid}", ['nombre' => 'x'])->assertForbidden();
    olvidarAutenticacion();
    ($this->comoA)($lector)->getJson('/api/v1/organizacion/regiones')->assertForbidden();
});

it('un usuario de sucursal solo ve y edita su sucursal', function () {
    $gerente = usuarioConPermisos($this->a, ['organizacion.sucursal.ver', 'organizacion.sucursal.editar'], $this->s1);

    $lista = ($this->comoA)($gerente)->getJson('/api/v1/organizacion/sucursales')->assertOk()->json('data.*.uuid');
    expect($lista)->toBe([$this->s1->uuid]);

    olvidarAutenticacion();
    ($this->comoA)($gerente)->patchJson("/api/v1/organizacion/sucursales/{$this->s1->uuid}", ['nombre' => 'Centro'])->assertOk();
    olvidarAutenticacion();
    ($this->comoA)($gerente)->getJson("/api/v1/organizacion/sucursales/{$this->s2->uuid}")->assertForbidden();
    olvidarAutenticacion();
    ($this->comoA)($gerente)->patchJson("/api/v1/organizacion/sucursales/{$this->s2->uuid}", ['nombre' => 'x'])->assertForbidden();
});

it('un gerente regional crea sucursales en su región pero no fuera', function () {
    $regional = usuarioConPermisos($this->a, ['organizacion.sucursal.ver', 'organizacion.sucursal.crear'], $this->r1);

    ($this->comoA)($regional)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S-R1', 'nombre' => 'En R1', 'zona' => $this->z1->uuid])
        ->assertCreated()->assertJsonPath('data.region_uuid', $this->r1->uuid)->assertJsonPath('data.zona_uuid', $this->z1->uuid);
    olvidarAutenticacion();
    ($this->comoA)($regional)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S-R2', 'nombre' => 'En R2', 'region' => $this->r2->uuid])->assertForbidden();
    olvidarAutenticacion();
    ($this->comoA)($regional)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S-E', 'nombre' => 'Sin región'])->assertForbidden();
    olvidarAutenticacion();

    $lista = ($this->comoA)($regional)->getJson('/api/v1/organizacion/sucursales')->json('data.*.uuid');
    expect($lista)->toContain($this->s1->uuid)->not->toContain($this->s2->uuid);
});

it('rechaza zona y región incoherentes', function () {
    ($this->comoA)()->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S-X', 'nombre' => 'X', 'zona' => $this->z1->uuid, 'region' => $this->r2->uuid])
        ->assertStatus(422);
});

it('guarda sucursal con dirección, ubicación PostGIS y límites como cadenas', function () {
    $r = ($this->comoA)()->postJson('/api/v1/organizacion/sucursales', [
        'codigo' => 'CDMX-01', 'nombre' => 'Centro', 'direccion' => ['calle' => 'Madero', 'estado' => 'CDMX', 'codigo_postal' => '06000'],
        'latitud' => 19.4326, 'longitud' => -99.1332, 'limite_efectivo' => '250000.50',
    ])->assertCreated();

    $r->assertJsonPath('data.limite_efectivo', '250000.50')
        ->assertJsonPath('data.direccion.estado', 'CDMX')
        ->assertJsonPath('data.ubicacion.latitud', 19.4326);

    $cerca = ($this->comoA)()->getJson('/api/v1/organizacion/sucursales/cercanas?latitud=19.4330&longitud=-99.1330&radio_metros=500')
        ->assertOk()->json('data');
    expect(collect($cerca)->pluck('codigo')->all())->toBe(['CDMX-01'])
        ->and($cerca[0]['distancia_metros'])->toBeLessThan(100);
});

it('administra nodos con máquina de estados e historial', function () {
    $uuid = ($this->comoA)()->postJson('/api/v1/organizacion/nodos', [
        'codigo' => 'N-01', 'nombre' => 'Módulo mercado', 'sucursal' => $this->s1->uuid, 'tipo_nodo' => $this->tipo->uuid,
        'limite_efectivo' => '50000.00', 'responsable' => $this->admin->uuid,
    ])->assertCreated()->assertJsonPath('data.estado_operativo', 'activo')->assertJsonPath('data.sucursal_uuid', $this->s1->uuid)->json('data.uuid');

    ($this->comoA)()->postJson("/api/v1/organizacion/nodos/{$uuid}/estado", ['estado_operativo' => 'suspendido', 'motivo' => 'Remodelación'])->assertOk();
    ($this->comoA)()->postJson("/api/v1/organizacion/nodos/{$uuid}/estado", ['estado_operativo' => 'cerrado'])->assertOk();
    ($this->comoA)()->postJson("/api/v1/organizacion/nodos/{$uuid}/estado", ['estado_operativo' => 'activo'])->assertStatus(422);
    ($this->comoA)()->postJson("/api/v1/organizacion/nodos/{$uuid}/responsable", ['responsable' => null])->assertStatus(422);

    $nodo = enEmpresa($this->a, fn () => NodoOperativo::query()->where('uuid', $uuid)->firstOrFail());
    $historial = enEmpresa($this->a, fn () => HistorialAsignacionNodo::query()->where('nodo_operativo_id', $nodo->id)->orderBy('id')->get());

    expect($historial)->toHaveCount(3)
        ->and($historial->whereNull('vigente_hasta'))->toHaveCount(1)
        ->and($historial->last()->estado_operativo->value)->toBe('cerrado')
        ->and($historial->first()->responsable_usuario_id)->toBe($this->admin->id);
});

it('no desactiva una sucursal con nodos activos', function () {
    enEmpresa($this->a, fn () => NodoOperativo::factory()->enSucursal($this->s2)->create());
    ($this->comoA)()->postJson("/api/v1/organizacion/sucursales/{$this->s2->uuid}/estado", ['estado' => 'inactiva'])->assertStatus(422);
});

it('administra horarios de operación por sucursal', function () {
    $uuid = ($this->comoA)()->postJson('/api/v1/organizacion/horarios', ['sucursal' => $this->s1->uuid, 'dia_semana' => 1, 'apertura' => '09:00', 'cierre' => '18:00'])
        ->assertCreated()->assertJsonPath('data.zona_horaria', 'America/Mexico_City')->assertJsonPath('data.sucursal_uuid', $this->s1->uuid)->json('data.uuid');

    ($this->comoA)()->postJson('/api/v1/organizacion/horarios', ['sucursal' => $this->s1->uuid, 'dia_semana' => 1, 'apertura' => '18:00', 'cierre' => '09:00'])->assertStatus(422);
    ($this->comoA)()->getJson("/api/v1/organizacion/horarios?sucursal={$this->s1->uuid}")->assertOk()->assertJsonCount(1, 'data');
    ($this->comoA)()->patchJson("/api/v1/organizacion/horarios/{$uuid}", ['apertura' => '08:30', 'cierre' => '17:00'])->assertOk()->assertJsonPath('data.apertura', '08:30');
    ($this->comoA)()->deleteJson("/api/v1/organizacion/horarios/{$uuid}")->assertNoContent();
});

it('pagina por cursor', function () {
    enEmpresa($this->a, fn () => Region::factory()->count(5)->create());

    $p1 = ($this->comoA)()->getJson('/api/v1/organizacion/regiones?por_pagina=3')->assertOk();
    expect($p1->json('data'))->toHaveCount(3)->and($p1->json('meta.next_cursor'))->not->toBeNull();

    $p2 = ($this->comoA)()->getJson('/api/v1/organizacion/regiones?por_pagina=3&cursor='.$p1->json('meta.next_cursor'))->assertOk();
    expect($p2->json('data'))->toHaveCount(3)
        ->and(array_intersect($p1->json('data.*.uuid'), $p2->json('data.*.uuid')))->toBe([]);
});

it('administra dispositivos: revocar cierra sesiones y es auditado', function () {
    $gestor = usuarioConPermisos($this->a, ['organizacion.sucursal.ver'], $this->s1);
    $tokenGestor = tokenApi($gestor, $this->a, 'equipo-gestor-1234567890');
    $disp = enEmpresa($this->a, fn () => Dispositivo::query()->where('usuario_id', $gestor->id)->firstOrFail());

    ($this->comoA)()->getJson('/api/v1/organizacion/dispositivos')->assertOk()->assertJsonMissingPath('data.0.identificador_hash');
    ($this->comoA)()->postJson("/api/v1/organizacion/dispositivos/{$disp->uuid}/revocar", ['motivo' => 'Robo'])
        ->assertOk()->assertJsonPath('data.estado', 'revocado');

    olvidarAutenticacion();
    $this->withToken($tokenGestor)->getJson('/api/v1/yo')->assertUnauthorized();
    ($this->comoA)()->postJson("/api/v1/organizacion/dispositivos/{$disp->uuid}/autorizar")->assertStatus(422);
});

it('un supervisor de sucursal solo administra dispositivos de su sucursal', function () {
    $supervisor = usuarioConPermisos($this->a, ['organizacion.dispositivo.ver', 'organizacion.dispositivo.bloquear'], $this->s1);
    $g1 = usuarioConPermisos($this->a, ['organizacion.sucursal.ver'], $this->s1);
    $g2 = usuarioConPermisos($this->a, ['organizacion.sucursal.ver'], $this->s2);
    tokenApi($g1, $this->a, 'equipo-g1-123456789012');
    tokenApi($g2, $this->a, 'equipo-g2-123456789012');
    $d2 = enEmpresa($this->a, fn () => Dispositivo::query()->where('usuario_id', $g2->id)->firstOrFail());

    $lista = ($this->comoA)($supervisor)->getJson('/api/v1/organizacion/dispositivos')->assertOk()->json('data.*.usuario.uuid');
    expect($lista)->toContain($g1->uuid)->not->toContain($g2->uuid);

    olvidarAutenticacion();
    ($this->comoA)($supervisor)->postJson("/api/v1/organizacion/dispositivos/{$d2->uuid}/bloquear")->assertForbidden();
});

it('rechaza uuids malformados con 404 y sin autenticación con 401', function () {
    ($this->comoA)()->getJson('/api/v1/organizacion/sucursales/1')->assertNotFound();
    olvidarAutenticacion();
    $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/organizacion/sucursales')->assertUnauthorized();
});
