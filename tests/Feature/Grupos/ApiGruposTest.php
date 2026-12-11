<?php

use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Permisos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Grupos\Soporte\EscenarioGrupos as E;

/*
 * API v1 de Grupos con el Autorizador REAL. Ámbito por sucursal del grupo.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    E::politica(3, 6);
    $this->sucursalA = Sucursal::factory()->create();
    $this->sucursalB = Sucursal::factory()->create();
    $this->todos = array_keys(Permisos::definiciones());
    $this->promotorA = usuarioConPermisos($this->empresa, $this->todos, $this->sucursalA);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->empresa->id);
    $this->actingAs($this->promotorA, 'sanctum');
});

function cuerpoGrupo(Sucursal $sucursal, array $extra = []): array
{
    return array_merge([
        'nombre' => 'Las Margaritas',
        'sucursal_uuid' => $sucursal->uuid,
        'dia_reunion' => 3,
        'hora_reunion' => '09:00',
        'lugar_reunion' => 'Salón ejidal',
        'fecha_formacion' => '2026-01-05',
        'latitud' => '20.659698',
        'longitud' => '-103.349609',
    ], $extra);
}

it('forma un grupo de forma idempotente, sin ids internos, con día y hora de reunión', function () {
    $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA))->assertStatus(428);
    $r1 = $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA), ['Idempotency-Key' => 'g-1'])
        ->assertCreated()
        ->assertJsonPath('data.reunion.dia', 3)
        ->assertJsonPath('data.reunion.hora', '09:00')
        ->assertJsonPath('data.reunion.ubicacion.latitud', '20.659698')
        ->assertJsonPath('data.sucursal_uuid', $this->sucursalA->uuid)
        ->assertJsonPath('data.estado', 'formacion');
    $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA), ['Idempotency-Key' => 'g-1'])->assertOk()->assertJsonPath('data.uuid', $r1->json('data.uuid'));
    $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA, ['nombre' => 'Otro']), ['Idempotency-Key' => 'g-1'])->assertConflict();

    expect($r1->json('data'))->not->toHaveKey('id')
        ->and(GrupoSolidario::query()->count())->toBe(1);
});

it('rechaza coordenadas y montos enviados como números JSON', function () {
    $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA, ['latitud' => 20.6597, 'longitud' => -103.3496]), ['Idempotency-Key' => 'g-2'])
        ->assertUnprocessable()->assertJsonValidationErrors(['latitud', 'longitud']);

    [$grupo] = E::grupoActivo(3, null, $this->sucursalA);
    $integrante = $grupo->integrantesActivos()->first();
    $this->postJson("/api/v1/grupos/{$grupo->uuid}/ciclos", ['montos' => [['integrante_uuid' => $integrante->uuid, 'monto' => 5000.5]]], ['Idempotency-Key' => 'c-f'])
        ->assertUnprocessable()->assertJsonValidationErrors('montos.0.monto');
    expect(DB::table('ciclos_grupo')->count())->toBe(0);
});

it('recorre por API altas, activación, elegibilidad, conteo H/M y ciclo', function () {
    $grupo = $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalA), ['Idempotency-Key' => 'g-3'])->assertCreated()->json('data.uuid');
    foreach ([['M', 'presidenta'], ['M', 'tesorera'], ['H', 'integrante']] as $i => [$sexo, $cargo]) {
        $persona = E::persona($sexo);
        $this->postJson("/api/v1/grupos/{$grupo}/integrantes", ['persona_uuid' => $persona->uuid, 'cargo' => $cargo, 'fecha_alta' => '2026-01-05'], ['Idempotency-Key' => "i-{$i}"])
            ->assertCreated()->assertJsonPath('data.cargo', $cargo);
    }
    $this->postJson("/api/v1/grupos/{$grupo}/integrantes", ['persona_uuid' => $persona->uuid], ['Idempotency-Key' => 'i-dup'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'grupos.integrante_duplicada');

    $this->postJson("/api/v1/grupos/{$grupo}/estado", ['estado' => 'activo', 'motivo' => 'Capacitación concluida'])->assertOk()->assertJsonPath('data.estado', 'activo');
    $this->getJson("/api/v1/grupos/{$grupo}")->assertOk()
        ->assertJsonPath('data.integrantes.mujeres', 2)
        ->assertJsonPath('data.integrantes.hombres', 1)
        ->assertJsonCount(3, 'data.integrantes_activas');
    $this->getJson("/api/v1/grupos/{$grupo}/elegibilidad")->assertOk()->assertJsonPath('data.elegible', true);

    $ciclo = $this->postJson("/api/v1/grupos/{$grupo}/ciclos", ['fecha_inicio' => '2026-02-01'], ['Idempotency-Key' => 'c-1'])
        ->assertCreated()->assertJsonPath('data.numero', 1)->assertJsonCount(3, 'data.participaciones')->json('data.uuid');
    $this->postJson("/api/v1/grupos/{$grupo}/ciclos/{$ciclo}/cerrar", ['fecha_fin' => '2026-06-01'])->assertOk()->assertJsonPath('data.estado', 'cerrado');
    $this->getJson("/api/v1/grupos/{$grupo}/ciclos")->assertOk()->assertJsonCount(1, 'data')->assertJsonStructure(['data', 'links', 'meta']);
    $this->getJson("/api/v1/grupos?sucursal_uuid={$this->sucursalA->uuid}&dia_reunion=3")->assertOk()->assertJsonCount(1, 'data');
});

it('niega por ámbito de sucursal y por permiso faltante (Autorizador real)', function () {
    [$grupoB] = enEmpresa($this->empresa, fn () => E::grupoActivo(3, null, $this->sucursalB));
    app(ContextoEmpresa::class)->establecer($this->empresa->id);

    $this->getJson("/api/v1/grupos/{$grupoB->uuid}")->assertForbidden();
    $this->postJson('/api/v1/grupos', cuerpoGrupo($this->sucursalB), ['Idempotency-Key' => 'g-b'])->assertForbidden();
    $this->getJson('/api/v1/grupos')->assertForbidden();
    $this->getJson("/api/v1/grupos?sucursal_uuid={$this->sucursalA->uuid}")->assertOk();

    $lector = usuarioConPermisos($this->empresa, [Permisos::GRUPO_VER, Permisos::INTEGRANTE_VER], $this->sucursalB);
    $this->actingAs($lector, 'sanctum');
    $this->getJson("/api/v1/grupos/{$grupoB->uuid}")->assertOk();
    $this->postJson("/api/v1/grupos/{$grupoB->uuid}/integrantes", ['persona_uuid' => E::persona()->uuid], ['Idempotency-Key' => 'i-x'])->assertForbidden();
    $this->postJson("/api/v1/grupos/{$grupoB->uuid}/estado", ['estado' => 'suspendido', 'motivo' => 'Sin permiso'])->assertForbidden();
    $this->postJson("/api/v1/grupos/{$grupoB->uuid}/ciclos", [], ['Idempotency-Key' => 'c-x'])->assertForbidden();
    $this->putJson('/api/v1/grupos/politicas', ['tipo_producto' => 'grupal', 'minimo_integrantes' => 1, 'maximo_integrantes' => 2])->assertForbidden();

    expect(DB::table('ciclos_grupo')->count())->toBe(0)->and($grupoB->refresh()->estado->value)->toBe('activo');
});

it('aísla por empresa: un grupo de otra empresa responde 404', function () {
    $otra = Empresa::factory()->create();
    $ajeno = enEmpresa($otra, fn () => GrupoSolidario::factory()->create());
    app(ContextoEmpresa::class)->establecer($this->empresa->id);

    $this->getJson("/api/v1/grupos/{$ajeno->uuid}")->assertNotFound();
    $this->getJson("/api/v1/grupos/{$ajeno->uuid}/integrantes")->assertNotFound();
    $this->getJson('/api/v1/grupos/no-es-uuid')->assertNotFound();
});

it('gestiona políticas de integrantes con permiso y auditoría', function () {
    $admin = usuarioConPermisos($this->empresa, [Permisos::POLITICA_VER, Permisos::POLITICA_GESTIONAR]);
    $this->actingAs($admin, 'sanctum');

    $this->putJson('/api/v1/grupos/politicas', ['tipo_producto' => 'grupal', 'minimo_integrantes' => 5, 'maximo_integrantes' => 4])->assertUnprocessable();
    $this->putJson('/api/v1/grupos/politicas', ['tipo_producto' => 'grupal', 'minimo_integrantes' => 4, 'maximo_integrantes' => 25])
        ->assertOk()->assertJsonPath('data.minimo_integrantes', 4);
    $this->getJson('/api/v1/grupos/politicas')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.maximo_integrantes', 25);

    expect(DB::table('bitacoras_auditoria')->where('accion', 'grupos.politica.gestionar')->count())->toBe(1);
});

it('funciona con la pila completa (token de dispositivo y middleware de contexto)', function () {
    $this->withMiddleware();
    olvidarAutenticacion();
    E::formar($this->sucursalA);

    $this->withHeaders(encabezadosApi($this->promotorA, $this->empresa))
        ->getJson("/api/v1/grupos?sucursal_uuid={$this->sucursalA->uuid}")->assertOk()->assertJsonCount(1, 'data');
    olvidarAutenticacion();
    $this->withHeaders(encabezadosApi($this->promotorA, $this->empresa))->getJson('/api/v1/grupos')->assertForbidden();
});
