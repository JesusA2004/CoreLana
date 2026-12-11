<?php

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Permisos as P;
use App\Dominios\Rutas\Servicios\ConfiguracionRutas;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Gestor volante: cubre una ruta durante la ausencia del gestor fijo.
 * Reloj: jueves 2026-12-10 10:00 local (16:00 UTC).
 */

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    $this->sucursalVolante = Sucursal::factory()->create(['zona_horaria' => 'America/Mexico_City']);
    $this->volante = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursalVolante);
    $this->volanteLocal = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $this->gerente = usuarioConPermisos($this->empresa, [P::COBERTURA_AUTORIZAR, P::COBERTURA_VER], $this->sucursal);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
});

/** Crea y autoriza una cobertura del volante por servicio. */
function terCobertura($prueba, string $desde, ?string $hasta, string $motivo = 'vacaciones', ?User $volante = null, $ruta = null): CoberturaRuta
{
    $servicio = app(ServicioCoberturas::class);
    $c = $servicio->crear($ruta ?? $prueba->ruta, $volante ?? $prueba->volante, [
        'motivo' => $motivo, 'desde' => CarbonImmutable::parse($desde, 'UTC'), 'hasta' => $hasta === null ? null : CarbonImmutable::parse($hasta, 'UTC'),
    ], $prueba->supervisor);

    return $servicio->autorizar($c, $prueba->gerente);
}

it('crea por API, exige segregación al autorizar y registra el historial como rol volante', function () {
    $this->actingAs($this->supervisor, 'sanctum');
    $r = $this->postJson('/api/v1/rutas/coberturas', [
        'ruta_uuid' => $this->ruta->uuid, 'gestor_volante_uuid' => $this->volanteLocal->uuid, 'motivo' => 'incapacidad',
        'detalle' => 'Incapacidad IMSS', 'desde' => '2026-12-10T14:00:00Z', 'hasta' => '2026-12-17T14:00:00Z',
    ])->assertCreated()
        ->assertJsonPath('data.entre_sucursales', false)->assertJsonPath('data.sucursal_volante_uuid', $this->sucursal->uuid)
        ->assertJsonPath('data.estado', 'programada')->assertJsonPath('data.gestor_titular_uuid', $this->gestor->uuid)
        ->assertJsonPath('data.suspende_gestor_fijo', true)->assertJsonPath('data.autorizada_por_uuid', null);
    $uuid = $r->json('data.uuid');

    // El solicitante no puede autorizar (ni tiene el permiso); el gerente sí.
    $this->postJson("/api/v1/rutas/coberturas/{$uuid}/autorizar")->assertForbidden();
    $this->actingAs($this->gerente, 'sanctum');
    $this->postJson("/api/v1/rutas/coberturas/{$uuid}/autorizar")->assertOk()
        ->assertJsonPath('data.estado', 'activa')->assertJsonPath('data.autorizada_por_uuid', $this->gerente->uuid);
    $this->postJson("/api/v1/rutas/coberturas/{$uuid}/autorizar")->assertStatus(409);

    $h = DB::table('historial_asignaciones_ruta')->where('rol', 'volante')->sole();
    expect($h->usuario_id)->toBe($this->volanteLocal->id)
        ->and(CarbonImmutable::parse($h->vigente_hasta)->equalTo(CarbonImmutable::parse('2026-12-17 14:00:00', 'UTC')))->toBeTrue();

    // "Gestor vigente" sigue siendo el titular; "quién opera" es el volante.
    $resolutor = app(ResolutorCoberturaRuta::class);
    expect(app(ServicioRutas::class)->gestorVigente($this->ruta, now(), RolAsignacionRuta::Titular))->toBe($this->gestor->id)
        ->and($resolutor->gestorOperativo($this->ruta, now()))->toBe($this->volanteLocal->id)
        ->and($resolutor->gestorOperativo($this->ruta, CarbonImmutable::parse('2026-12-18 16:00:00', 'UTC')))->toBe($this->gestor->id);

    $evento = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'rutas.cobertura_autorizada')->value('carga'), true);
    expect($evento['gestor_volante_uuid'])->toBe($this->volanteLocal->uuid)->and($evento['motivo'])->toBe('incapacidad');
});

it('un volante de otra sucursal requiere autorización regional o superior (queda registrada)', function () {
    $this->actingAs($this->supervisor, 'sanctum');
    $uuid = $this->postJson('/api/v1/rutas/coberturas', [
        'ruta_uuid' => $this->ruta->uuid, 'gestor_volante_uuid' => $this->volante->uuid, 'motivo' => 'vacaciones', 'desde' => '2026-12-10T14:00:00Z',
    ])->assertCreated()->assertJsonPath('data.entre_sucursales', true)
        ->assertJsonPath('data.sucursal_volante_uuid', $this->sucursalVolante->uuid)->json('data.uuid');

    // El gerente de la sucursal no basta.
    $this->actingAs($this->gerente, 'sanctum')->postJson("/api/v1/rutas/coberturas/{$uuid}/autorizar")->assertForbidden();

    $regional = usuarioConPermisos($this->empresa, [P::COBERTURA_AUTORIZAR, P::COBERTURA_AUTORIZAR_ENTRE_SUCURSALES]);
    $this->actingAs($regional, 'sanctum')->postJson("/api/v1/rutas/coberturas/{$uuid}/autorizar")->assertOk()
        ->assertJsonPath('data.autorizada_por_uuid', $regional->uuid)->assertJsonPath('data.entre_sucursales', true);
});

it('rechaza coberturas traslapadas en la misma ruta (restricción de exclusión)', function () {
    terCobertura($this, '2026-12-10 14:00', '2026-12-15 14:00');
    $otro = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursalVolante);

    expect(fn () => terCobertura($this, '2026-12-14 14:00', null, 'otro', $otro))
        ->toThrow(fn (ErrorRutas $e) => expect($e->codigo)->toBe('rutas.cobertura_traslapada'));

    // Contigua (sin traslape, rango semiabierto) sí se permite.
    terCobertura($this, '2026-12-15 14:00', '2026-12-20 14:00', 'otro', $otro);

    // A nivel base de datos también.
    expect(fn () => DB::transaction(fn () => DB::table('coberturas_ruta')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'ruta_id' => $this->ruta->id,
        'gestor_volante_id' => $otro->id, 'motivo' => 'otro', 'desde' => '2026-12-12 00:00Z', 'hasta' => '2026-12-13 00:00Z',
        'estado' => 'programada', 'solicitada_por' => $this->supervisor->id, 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);
});

it('un volante cubre varias rutas a la vez (por omisión); la empresa puede restringirlo', function () {
    terCobertura($this, '2026-12-10 14:00', '2026-12-15 14:00');
    $ruta2 = terRutaConCorredor($this->sucursal, usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal));
    $ruta3 = terRutaConCorredor($this->sucursal, usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal));

    expect(terCobertura($this, '2026-12-12 14:00', '2026-12-13 14:00', 'permiso', null, $ruta2)->autorizada_por)->toBe($this->gerente->id);

    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.cobertura.volante_multiples_rutas', TipoConfiguracion::Booleano, false);
    app()->forgetInstance(ConfiguracionRutas::class);
    expect(fn () => terCobertura($this, '2026-12-12 14:00', '2026-12-13 14:00', 'permiso', null, $ruta3))
        ->toThrow(fn (ErrorRutas $e) => expect($e->codigo)->toBe('rutas.volante_ocupado'));
});

it('el volante inicia jornada en la ruta cubierta solo durante la vigencia y la jornada guarda la cobertura', function () {
    $this->actingAs($this->volante, 'sanctum');
    $iniciar = fn () => $this->postJson('/api/v1/rutas/jornadas', [
        'ruta_uuid' => $this->ruta->uuid, 'aviso_privacidad_version' => 'v1', 'acepta_aviso_privacidad' => true,
    ]);

    $iniciar()->assertForbidden(); // fuera de su ámbito y sin cobertura

    // Programada para mañana: todavía no.
    $c = terCobertura($this, '2026-12-11 14:00', '2026-12-12 14:00');
    $iniciar()->assertForbidden();

    // Sin autorizar no vale aunque esté en fechas.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 16:00', 'UTC'));
    $r = $iniciar()->assertCreated()->assertJsonPath('data.cobertura_uuid', $c->uuid);
    expect(DB::table('jornadas_campo')->where('uuid', $r->json('data.uuid'))->value('cobertura_id'))->toBe($c->id);
    app(ServicioJornadas::class)->cerrar(JornadaCampo::query()->where('uuid', $r->json('data.uuid'))->sole(), $this->volante);

    // Vencida.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-12 16:00', 'UTC'));
    $iniciar()->assertForbidden();
});

it('una cobertura sin autorizar no habilita al volante', function () {
    app(ServicioCoberturas::class)->crear($this->ruta, $this->volante, ['motivo' => 'vacaciones', 'desde' => CarbonImmutable::parse('2026-12-10 14:00', 'UTC')], $this->supervisor);
    expect(app(ResolutorCoberturaRuta::class)->coberturaVigente($this->ruta, now()))->toBeNull();
});

it('suspende al gestor fijo solo si el motivo implica ausencia', function () {
    $this->actingAs($this->gestor, 'sanctum');
    $iniciar = fn () => $this->postJson('/api/v1/rutas/jornadas', [
        'ruta_uuid' => $this->ruta->uuid, 'aviso_privacidad_version' => 'v1', 'acepta_aviso_privacidad' => true,
    ]);

    $c = terCobertura($this, '2026-12-10 14:00', '2026-12-12 14:00', 'enfermedad');
    $iniciar()->assertForbidden()->assertJsonPath('error.codigo', 'rutas.gestor_suspendido');

    // Al finalizar la cobertura recupera el acceso.
    app(ServicioCoberturas::class)->finalizar($c, $this->supervisor, 'Regresó');
    expect($c->refresh()->estado->value)->toBe('finalizada');
    $iniciar()->assertCreated();
});

it('con motivo "permiso"/"otro" el gestor fijo conserva el acceso', function () {
    terCobertura($this, '2026-12-10 14:00', '2026-12-12 14:00', 'otro');
    $this->actingAs($this->gestor, 'sanctum');
    $this->postJson('/api/v1/rutas/jornadas', [
        'ruta_uuid' => $this->ruta->uuid, 'aviso_privacidad_version' => 'v1', 'acepta_aviso_privacidad' => true,
    ])->assertCreated()->assertJsonPath('data.cobertura_uuid', null);
});

it('las alertas del volante usan el corredor de la ruta cubierta y van a él y a su gerente', function () {
    $rolGerente = crearRolConPermisos($this->empresa, [P::ALERTA_VER], 'gerente_sucursal');
    $gerenteRuta = User::factory()->create();
    asignarAmbito($gerenteRuta, $this->empresa, $this->sucursal, $rolGerente);
    $gerenteVolante = User::factory()->create();
    asignarAmbito($gerenteVolante, $this->empresa, $this->sucursalVolante, $rolGerente);

    terCobertura($this, '2026-12-10 14:00', '2026-12-12 14:00');
    $jornada = terIniciarJornada($this->volante, $this->ruta);
    $puntos = [terPunto(0.0020, 1), terPunto(0.0020, 2), terPunto(0.0020, 3)];
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(4));
    app(ServicioRastreo::class)->ingestar($jornada, $puntos, null, null);

    $evento = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'rutas.alerta_fuera_de_ruta')->value('carga'), true);
    $esperados = [$gerenteRuta->uuid, $gerenteVolante->uuid];
    sort($esperados);

    expect($evento['destinatarios']['gestor'])->toBe([$this->volante->uuid])
        ->and($evento['destinatarios']['supervisores'])->toBe($esperados)
        ->and($evento['ruta']['uuid'])->toBe($this->ruta->uuid);
});

it('rutasQueOperaHoy devuelve propias no suspendidas + cubiertas como volante', function () {
    $propiaVolante = terRutaConCorredor($this->sucursalVolante, $this->volante);
    $c = terCobertura($this, '2026-12-10 06:00', '2026-12-13 06:00', 'vacaciones'); // cubre todo el día local

    $resolutor = app(ResolutorCoberturaRuta::class);
    $delVolante = collect($resolutor->rutasQueOperaHoy($this->volante))->map(fn ($r) => [$r['ruta']->id, $r['rol']->value, $r['cobertura']?->id])->all();
    expect($delVolante)->toBe([[$propiaVolante->id, 'titular', null], [$this->ruta->id, 'volante', $c->id]])
        ->and($resolutor->rutasQueOperaHoy($this->gestor))->toBe([]);

    // Por API (paquete offline): /rutas/mias.
    $this->actingAs($this->volante, 'sanctum');
    $this->getJson('/api/v1/rutas/mias')->assertOk()
        ->assertJsonPath('data.1.uuid', $this->ruta->uuid)->assertJsonPath('data.1.rol', 'volante')
        ->assertJsonPath('data.1.cobertura_uuid', $c->uuid);

    // Otro día: el gestor recupera su ruta y el volante ya no la tiene.
    $despues = CarbonImmutable::parse('2026-12-14 16:00', 'UTC');
    expect($resolutor->rutasQueOperaHoy($this->gestor, $despues))->toHaveCount(1)
        ->and($resolutor->rutasQueOperaHoy($this->volante, $despues))->toHaveCount(1);
});

it('no permite coberturas de otra empresa ni con el propio gestor como volante', function () {
    expect(fn () => terCobertura($this, '2026-12-10 14:00', null, 'otro', $this->gestor))
        ->toThrow(ErrorRutas::class);

    $c = terCobertura($this, '2026-12-10 14:00', null);
    $otra = Empresa::factory()->create();
    $ajeno = usuarioConPermisos($otra, [P::COBERTURA_VER, P::COBERTURA_AUTORIZAR]);
    app(ContextoEmpresa::class)->establecer($otra->id);
    $this->actingAs($ajeno, 'sanctum');
    $this->getJson("/api/v1/rutas/coberturas/{$c->uuid}")->assertNotFound();
});
