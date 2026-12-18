<?php

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\PlanRotacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos as P;
use App\Dominios\Rutas\Servicios\ConfiguracionRutas;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRotaciones;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Dominios\Rutas\Trabajos\EjecutarPlanRotacion;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Rotación de titulares: A tiene R1, B tiene R2, C tiene R3; D no tiene ruta.
 * Política "un gestor = una ruta" activa (restricción diferible rutas_titular_una_ruta).
 * fecha_efectiva = TER_AHORA + 1 h; se ejecuta a TER_AHORA + 2 h.
 */

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->a] = terEscenario();
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.gestor_una_ruta', TipoConfiguracion::Booleano, true);
    app()->forgetInstance(ConfiguracionRutas::class);

    // La ruta del escenario se creó antes de activar la política.
    DB::table('historial_asignaciones_ruta')->delete();
    DB::table('rutas')->delete();
    $this->b = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->c = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->d = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->r1 = terRutaConCorredor($this->sucursal, $this->a);
    $this->r2 = terRutaConCorredor($this->sucursal, $this->b);
    $this->r3 = terRutaConCorredor($this->sucursal, $this->c);

    $this->creador = usuarioConPermisos($this->empresa, [P::ROTACION_CREAR, P::ROTACION_VALIDAR, P::ROTACION_EJECUTAR, P::ROTACION_VER, P::RUTA_VER], $this->sucursal);
    $this->gerente = usuarioConPermisos($this->empresa, [P::ROTACION_AUTORIZAR, P::ROTACION_VER], $this->sucursal);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->creador, 'sanctum');
});

/** @param  array<int, array{0: Ruta, 1: User|null}>  $movs */
function rotCrear($t, array $movs, bool $permiteSinAsignar = false): string
{
    return $t->postJson('/api/v1/rutas/rotaciones', [
        'fecha_efectiva' => CarbonImmutable::parse(TER_AHORA, 'UTC')->addHour()->toIso8601String(),
        'motivo' => 'Rotación trimestral',
        'permite_sin_asignar' => $permiteSinAsignar,
        'movimientos' => array_map(fn ($m) => ['ruta_uuid' => $m[0]->uuid, 'gestor_entrante_uuid' => $m[1]?->uuid], $movs),
    ])->assertCreated()->json('data.uuid');
}

/** Valida (creador), autoriza (gerente) y ejecuta (creador) a TER_AHORA + 2 h. */
function rotCompleto($t, string $uuid, string $clave = 'rot-1')
{
    $v = $t->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertOk();
    $t->actingAs($t->gerente, 'sanctum')->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertOk();
    $t->actingAs($t->creador, 'sanctum');
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addHours(2));
    $t->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => $clave])->assertOk()
        ->assertJsonPath('data.estado', 'ejecutado');

    return $v->json('validacion');
}

function rotTitular(Ruta $r): ?int
{
    return DB::table('rutas')->where('id', $r->id)->value('gestor_titular_id');
}

it('traspaso simple: cierra y abre historial, avisa al gestor que queda sin ruta y emite el evento', function () {
    $uuid = rotCrear($this, [[$this->r1, $this->d]]);
    $validacion = rotCompleto($this, $uuid);

    expect(rotTitular($this->r1))->toBe($this->d->id)
        ->and(collect($validacion['advertencias'])->pluck('codigo')->all())->toBe(['gestor_sin_ruta'])
        ->and($validacion['advertencias'][0]['gestor_uuid'])->toBe($this->a->uuid);

    $plan = PlanRotacionRuta::query()->where('uuid', $uuid)->sole();
    $h = DB::table('historial_asignaciones_ruta')->where('ruta_id', $this->r1->id)->orderBy('id')->get();
    $efectiva = CarbonImmutable::parse(TER_AHORA, 'UTC')->addHour();
    expect($h)->toHaveCount(2)
        ->and($h[0]->usuario_id)->toBe($this->a->id)
        ->and(CarbonImmutable::parse($h[0]->vigente_hasta)->equalTo($efectiva))->toBeTrue()
        ->and($h[1]->usuario_id)->toBe($this->d->id)
        ->and(CarbonImmutable::parse($h[1]->vigente_desde)->equalTo($efectiva))->toBeTrue()
        ->and($h[1]->vigente_hasta)->toBeNull()
        ->and($h[1]->plan_rotacion_id)->toBe($plan->id);

    // "Gestor vigente" a una fecha anterior sigue siendo A (reportes históricos).
    expect(app(ServicioRutas::class)->gestorVigente($this->r1, CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(30)))->toBe($this->a->id);

    $evento = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'rutas.rotacion_ejecutada')->value('carga'), true);
    expect($evento['cartera_sigue_a'])->toBe('ruta')
        ->and($evento['movimientos'])->toEqualCanonicalizing([[
            'orden' => 1, 'ruta_uuid' => $this->r1->uuid, 'ruta_clave' => $this->r1->clave,
            'gestor_saliente_uuid' => $this->a->uuid, 'gestor_entrante_uuid' => $this->d->uuid,
        ]]);
});

it('cadena A→B→C: ejecuta primero la ruta que se libera', function () {
    // B deja R2 (entra C, que deja R3 sin titular explícito) y toma R1; A queda sin ruta.
    $uuid = rotCrear($this, [[$this->r1, $this->b], [$this->r2, $this->c], [$this->r3, null]], true);
    $v = rotCompleto($this, $uuid);

    expect(array_column($v['orden'], 'ruta_clave'))->toBe([$this->r3->clave, $this->r2->clave, $this->r1->clave])
        ->and($v['cadenas'])->toBe([[$this->r1->clave, $this->r2->clave, $this->r3->clave]])
        ->and($v['ciclos'])->toBe([])
        ->and(collect($v['advertencias'])->pluck('codigo')->sort()->values()->all())->toBe(['gestor_sin_ruta', 'ruta_sin_asignar'])
        ->and([rotTitular($this->r1), rotTitular($this->r2), rotTitular($this->r3)])->toBe([$this->b->id, $this->c->id, null]);
});

it('ciclo de 3 (A→B→C→A) se ejecuta sin titular temporal gracias a la restricción diferible', function () {
    // Fuera de un plan, la política impide dar a B una segunda ruta.
    expect(fn () => app(ServicioRutas::class)->asignarGestor($this->r1, RolAsignacionRuta::Titular, $this->b, $this->creador))
        ->toThrow(fn (ErrorRutas $e) => expect($e->codigo)->toBe('rutas.gestor_con_ruta'));

    $uuid = rotCrear($this, [[$this->r1, $this->b], [$this->r2, $this->c], [$this->r3, $this->a]]);
    $v = rotCompleto($this, $uuid);

    expect($v['ciclos'])->toHaveCount(1)->and($v['ciclos'][0])->toHaveCount(3)
        ->and($v['cadenas'])->toBe([])
        ->and($v['advertencias'])->toBe([])
        ->and([rotTitular($this->r1), rotTitular($this->r2), rotTitular($this->r3)])->toBe([$this->b->id, $this->c->id, $this->a->id])
        ->and(DB::table('historial_asignaciones_ruta')->whereNull('vigente_hasta')->count())->toBe(3);

    // La base de datos también rechaza dos rutas exclusivas con el mismo titular.
    expect(fn () => DB::transaction(function () {
        DB::table('rutas')->where('id', $this->r1->id)->update(['gestor_titular_id' => $this->a->id]);
        DB::statement('SET CONSTRAINTS rutas_titular_una_ruta IMMEDIATE');
    }))->toThrow(QueryException::class);
});

it('dejar una ruta sin asignar exige que el plan lo permita explícitamente', function () {
    $uuid = rotCrear($this, [[$this->r1, null]]);
    $r = $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertUnprocessable()
        ->assertJsonPath('data.estado', 'borrador');
    expect(collect($r->json('validacion.errores'))->pluck('codigo')->all())->toBe(['ruta_sin_asignar_no_permitida']);

    $uuid2 = rotCrear($this, [[$this->r2, null]], true);
    $v = rotCompleto($this, $uuid2);
    expect(collect($v['advertencias'])->pluck('codigo')->all())->toContain('ruta_sin_asignar')
        ->and(rotTitular($this->r2))->toBeNull();
});

it('bloquea gestores con jornada abierta; si se abre después de validar, la ejecución falla y revierte', function () {
    $jornada = terIniciarJornada($this->a, $this->r1);
    $uuid = rotCrear($this, [[$this->r1, $this->d]]);
    $r = $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertUnprocessable();
    expect($r->json('validacion.errores.0'))->toBe(['codigo' => 'jornada_abierta', 'gestor_uuid' => $this->a->uuid]);
    // Sobre de error estándar: codigo, mensaje claro y errores por campo.
    expect($r->json('error.codigo'))->toBe('rotacion_invalida')
        ->and($r->json('error.mensaje'))->toContain('jornada de campo abierta')
        ->and($r->json('error.errores.movimientos'))->toHaveCount(1)
        ->and($r->json('error.id_correlacion'))->toBeString();

    app(ServicioJornadas::class)->cerrar($jornada, $this->a);
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertOk()->assertJsonPath('data.estado', 'validado');
});

it('si un gestor abre jornada después de autorizado, la ejecución queda fallida sin cambios', function () {
    $uuid = rotCrear($this, [[$this->r1, $this->d]]);
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertOk();
    $this->actingAs($this->gerente, 'sanctum')->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertOk();
    terIniciarJornada($this->a, $this->r1);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addHours(2));

    $this->actingAs($this->creador, 'sanctum')
        ->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => 'x'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.plan_invalido');

    $plan = PlanRotacionRuta::query()->where('uuid', $uuid)->sole();
    expect($plan->estado->value)->toBe('fallido')->and($plan->error)->not->toBeNull()
        ->and(rotTitular($this->r1))->toBe($this->a->id)
        ->and(DB::table('eventos_outbox')->where('tipo', 'rutas.rotacion_ejecutada')->count())->toBe(0);
});

it('segregación: quien crea no autoriza; sin autorización no se ejecuta', function () {
    asignarAmbito($this->creador, $this->empresa, $this->sucursal, crearRolConPermisos($this->empresa, [P::ROTACION_AUTORIZAR]));
    $uuid = rotCrear($this, [[$this->r1, $this->d]]);
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertOk();

    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addHours(2));
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => 'a'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.plan_sin_autorizar');
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertForbidden();

    // Un gestor sin permisos de rotación tampoco autoriza.
    $this->actingAs($this->b, 'sanctum')->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertForbidden();
    $this->actingAs($this->gerente, 'sanctum')->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertOk()
        ->assertJsonPath('data.autorizado_por_uuid', $this->gerente->uuid);
    expect(DB::table('planes_rotacion_ruta')->where('uuid', $uuid)->value('autorizado_por'))->toBe($this->gerente->id);
});

it('la ejecución es idempotente (clave y estado del plan)', function () {
    $uuid = rotCrear($this, [[$this->r1, $this->d]]);
    rotCompleto($this, $uuid, 'k-1');

    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar")->assertStatus(428);
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => 'k-1'])->assertOk()->assertJsonPath('data.estado', 'ejecutado');
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => 'k-2'])->assertOk()->assertJsonPath('data.estado', 'ejecutado');

    expect(DB::table('eventos_outbox')->where('tipo', 'rutas.rotacion_ejecutada')->count())->toBe(1)
        ->and(DB::table('historial_asignaciones_ruta')->where('ruta_id', $this->r1->id)->count())->toBe(2);
});

it('planes grandes se ejecutan en la cola operaciones con progreso consultable', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.rotacion.movimientos_sincronos_max', TipoConfiguracion::Entero, 1);
    app()->forgetInstance(ConfiguracionRutas::class);
    Queue::fake();
    $uuid = rotCrear($this, [[$this->r1, $this->b], [$this->r2, $this->a]]);
    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/validar")->assertOk();
    $this->actingAs($this->gerente, 'sanctum')->postJson("/api/v1/rutas/rotaciones/{$uuid}/autorizar")->assertOk();
    $this->actingAs($this->creador, 'sanctum');
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addHours(2));

    $this->postJson("/api/v1/rutas/rotaciones/{$uuid}/ejecutar", [], ['Idempotency-Key' => 'q'])->assertStatus(202)
        ->assertJsonPath('data.estado', 'ejecutando');
    Queue::assertPushedOn('operaciones', EjecutarPlanRotacion::class);
    $this->getJson("/api/v1/rutas/rotaciones/{$uuid}/progreso")->assertOk()
        ->assertJsonPath('data.estado', 'ejecutando')->assertJsonPath('data.procesados', 0)->assertJsonPath('data.total', 2);

    $plan = PlanRotacionRuta::query()->where('uuid', $uuid)->sole();
    (new EjecutarPlanRotacion($this->empresa->id, $plan->id))->handle(app(ServicioRotaciones::class));

    $this->getJson("/api/v1/rutas/rotaciones/{$uuid}/progreso")->assertOk()
        ->assertJsonPath('data.estado', 'ejecutado')->assertJsonPath('data.procesados', 2)->assertJsonPath('data.porcentaje', 100);
    expect([rotTitular($this->r1), rotTitular($this->r2)])->toBe([$this->b->id, $this->a->id]);
});

it('historial de rutas del colaborador (titular y volante) por usuario o persona', function () {
    $uuid = rotCrear($this, [[$this->r1, $this->b], [$this->r2, $this->a]]);
    rotCompleto($this, $uuid);
    $folio = PlanRotacionRuta::query()->where('uuid', $uuid)->value('folio');

    // B además cubre R3 como volante.
    $servicio = app(ServicioCoberturas::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addHours(3));
    app()->forgetInstance(ConfiguracionRutas::class);
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.cobertura.volante_multiples_rutas', TipoConfiguracion::Booleano, true);
    $c = $servicio->autorizar($servicio->crear($this->r3, $this->b, ['motivo' => 'vacaciones', 'desde' => now()->addDay()->toImmutable(), 'hasta' => now()->addDays(3)->toImmutable()], $this->creador), $this->gerente);

    $persona = Persona::factory()->create();
    DB::table('colaboradores')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'persona_id' => $persona->id, 'numero_empleado' => 'E-1',
        'usuario_id' => $this->b->id, 'fecha_alta' => '2026-01-01', 'estado' => 'activo', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $filas = $this->getJson('/api/v1/rutas/colaboradores/historial-rutas?persona_uuid='.$persona->uuid)->assertOk()->json('data');
    expect(array_map(fn ($f) => [$f['ruta_clave'], $f['rol'], $f['vigente_hasta'] === null, $f['plan_rotacion_folio'], $f['cobertura_uuid']], $filas))->toBe([
        [$this->r2->clave, 'titular', false, null, null],
        [$this->r1->clave, 'titular', true, $folio, null],
        [$this->r3->clave, 'volante', false, null, $c->uuid],
    ]);

    // Un gestor ve su propio historial; el de otro, no.
    $this->actingAs($this->b, 'sanctum')->getJson('/api/v1/rutas/colaboradores/historial-rutas?usuario_uuid='.$this->b->uuid)->assertOk();
    $this->getJson('/api/v1/rutas/colaboradores/historial-rutas?usuario_uuid='.$this->a->uuid)->assertForbidden();
});
