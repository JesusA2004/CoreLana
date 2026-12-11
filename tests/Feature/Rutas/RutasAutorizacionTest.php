<?php

use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Servicios\ParticionesRastreo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    $this->supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->supervisor, 'sanctum');
});

function rutAlta($t, array $extra = [])
{
    return $t->postJson('/api/v1/rutas', $extra + [
        'clave' => 'EL-ORO', 'nombre' => 'El Oro', 'sucursal_uuid' => $t->sucursal->uuid, 'dias_operacion' => [1, 2, 3],
        'trayecto' => [[-78.50, 0.0], [-78.49, 0.0]], 'radio_corredor_metros' => 80, 'gestor_titular_uuid' => $t->gestor->uuid,
    ]);
}

it('CRUD de rutas con corredor, paradas e historial de gestores', function () {
    $r = rutAlta($this)->assertCreated()
        ->assertJsonPath('data.gestor_titular_uuid', $this->gestor->uuid)
        ->assertJsonPath('data.trayecto_planeado.type', 'LineString')
        ->assertJsonPath('data.corredor.type', 'MultiPolygon');
    $uuid = $r->json('data.uuid');
    expect($r->json('data'))->not->toHaveKey('id');

    rutAlta($this)->assertStatus(409);

    $this->patchJson("/api/v1/rutas/{$uuid}", ['nombre' => 'El Oro centro', 'trayecto' => null])->assertOk()
        ->assertJsonPath('data.nombre', 'El Oro centro')->assertJsonPath('data.corredor', null);

    ['cliente' => $cliente] = terClienteConDomicilio($this->sucursal, 0.0, TER_LNG);
    $this->putJson("/api/v1/rutas/{$uuid}/puntos", ['puntos' => [
        ['nombre' => 'Parada 1', 'cliente_uuid' => $cliente->uuid, 'ventana_inicio' => '09:00', 'ventana_fin' => '11:00'],
        ['nombre' => 'Parada 2'],
    ]])->assertOk()->assertJsonCount(2, 'data.puntos')->assertJsonPath('data.puntos.0.orden', 1);

    $nuevo = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addDay());
    $this->postJson("/api/v1/rutas/{$uuid}/gestores", ['rol' => 'titular', 'usuario_uuid' => $nuevo->uuid, 'motivo' => 'Cambio'])->assertOk();
    $this->postJson("/api/v1/rutas/{$uuid}/gestores", ['rol' => 'volante', 'usuario_uuid' => $nuevo->uuid])->assertUnprocessable();

    $this->getJson("/api/v1/rutas/{$uuid}/historial")->assertOk()->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/rutas/{$uuid}/gestor-vigente?fecha=".urlencode(TER_AHORA.'Z'))->assertOk()
        ->assertJsonPath('data.usuario_uuid', $this->gestor->uuid)->assertJsonPath('data.gestor_operativo_uuid', $this->gestor->uuid);
    $this->getJson("/api/v1/rutas/{$uuid}/gestor-vigente?fecha=".urlencode(now()->toIso8601String()))->assertOk()
        ->assertJsonPath('data.usuario_uuid', $nuevo->uuid);
});

it('una caja por ruta: misma sucursal, activa, única y con advertencia si el encargado no es el titular', function () {
    $caja = Caja::factory()->enSucursal($this->sucursal)->create(['responsable_usuario_id' => $this->gestor->id]);
    $r = rutAlta($this, ['caja_uuid' => $caja->uuid])->assertCreated()
        ->assertJsonPath('data.caja_uuid', $caja->uuid)->assertJsonPath('data.advertencias', []);

    // La misma caja en otra ruta ⇒ 409.
    rutAlta($this, ['clave' => 'SAN-DIEGO', 'caja_uuid' => $caja->uuid])->assertStatus(409)
        ->assertJsonPath('error.codigo', 'rutas.caja_asignada');

    // Caja de otra sucursal ⇒ rechazada.
    $otraSucursal = Caja::factory()->create();
    rutAlta($this, ['clave' => 'SAN-DIEGO', 'caja_uuid' => $otraSucursal->uuid])->assertUnprocessable()
        ->assertJsonPath('error.codigo', 'rutas.caja_invalida');

    // Encargado distinto del titular ⇒ advertencia (no bloquea).
    $otroGestor = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->postJson('/api/v1/rutas/'.$r->json('data.uuid').'/gestores', ['rol' => 'titular', 'usuario_uuid' => $otroGestor->uuid])
        ->assertOk()->assertJsonPath('data.advertencias.0.codigo', 'gestor_distinto_encargado_caja');

    // La base de datos también impide dos rutas con la misma caja.
    expect(fn () => DB::transaction(fn () => DB::table('rutas')->where('id', $this->ruta->id)->update(['caja_id' => $caja->id])))
        ->toThrow(QueryException::class);
});

it('rechaza una caja de otra empresa', function () {
    $otra = Empresa::factory()->create();
    $cajaAjena = enEmpresa($otra, fn () => Caja::factory()->create());
    app(ContextoEmpresa::class)->establecer($this->empresa->id);

    rutAlta($this, ['caja_uuid' => $cajaAjena->uuid])->assertUnprocessable()
        ->assertJsonPath('error.codigo', 'rutas.referencia_invalida');
    expect(DB::table('rutas')->where('clave', 'EL-ORO')->exists())->toBeFalse();
});

it('aísla por empresa y por ámbito: uuid ajeno 404, supervisor de otra sucursal 403, gestor sin en-vivo', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(3));
    app(ServicioRastreo::class)->ingestar($jornada, [terPunto(0.0001, 1), terPunto(0.0002, 2)], null, null);

    $vivo = $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonCount(1, 'data');
    expect($vivo->json('data.0.jornada_uuid'))->toBe($jornada->uuid)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'rutas.ubicaciones.consultadas')->count())->toBe(1);
    $this->getJson("/api/v1/rutas/jornadas/{$jornada->uuid}/recorrido")->assertOk();

    // Supervisor de otra sucursal: no ve el recorrido ni la posición.
    $ajeno = usuarioConPermisos($this->empresa, terPermisosSupervisor(), Sucursal::factory()->create());
    $this->actingAs($ajeno, 'sanctum');
    $this->getJson("/api/v1/rutas/jornadas/{$jornada->uuid}/recorrido")->assertForbidden();
    $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/rutas/'.$this->ruta->uuid)->assertForbidden();

    // El gestor ve su recorrido pero no el equipo.
    $this->actingAs($this->gestor, 'sanctum');
    $this->getJson("/api/v1/rutas/jornadas/{$jornada->uuid}/recorrido")->assertOk();
    $this->getJson('/api/v1/rutas/jornadas/en-vivo')->assertForbidden();

    // Al cerrar la jornada desaparece de "en vivo".
    app(ServicioJornadas::class)->cerrar($jornada, $this->gestor);
    $this->actingAs($this->supervisor, 'sanctum')->getJson('/api/v1/rutas/jornadas/en-vivo')->assertOk()->assertJsonCount(0, 'data');

    // Otra empresa: los uuid de esta responden 404.
    $otra = Empresa::factory()->create();
    $usuarioOtra = usuarioConPermisos($otra, terPermisosSupervisor());
    app(ContextoEmpresa::class)->establecer($otra->id);
    $this->actingAs($usuarioOtra, 'sanctum');
    $this->getJson('/api/v1/rutas/'.$this->ruta->uuid)->assertNotFound();
    $this->getJson("/api/v1/rutas/jornadas/{$jornada->uuid}")->assertNotFound();
});

it('crea particiones mensuales, mueve filas de DEFAULT y depura según retención', function () {
    // Un punto de diciembre cae en DEFAULT si aún no existe la partición del mes.
    DB::statement('DROP TABLE IF EXISTS puntos_rastreo_2026_12');
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(3));
    app(ServicioRastreo::class)->ingestar($jornada, [terPunto(0.0001, 1)], null, null);
    expect(DB::selectOne('SELECT count(*) n FROM ONLY puntos_rastreo_default')->n)->toBe(1);

    $creadas = app(ParticionesRastreo::class)->crear(2, CarbonImmutable::parse('2026-12-10'));
    expect($creadas)->toContain('puntos_rastreo_2026_12')
        ->and(DB::selectOne('SELECT count(*) n FROM puntos_rastreo_default')->n)->toBe(0)
        ->and(DB::selectOne('SELECT count(*) n FROM puntos_rastreo_2026_12')->n)->toBe(1)
        ->and(app(ParticionesRastreo::class)->crear(2, CarbonImmutable::parse('2026-12-10')))->toBe([]);

    app(ParticionesRastreo::class)->crear(0, CarbonImmutable::parse('2026-01-15'));
    $depuradas = app(ParticionesRastreo::class)->depurar(6, CarbonImmutable::parse('2026-12-10'));
    expect($depuradas)->toContain('puntos_rastreo_2026_01')->not->toContain('puntos_rastreo_2026_12');

    $this->artisan('corelana:rutas:particiones', ['--meses' => 1])->assertSuccessful();
});
