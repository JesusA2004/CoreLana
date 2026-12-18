<?php

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Servicios\EvaluadorRastreo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Trabajos\EvaluarPuntosJornada;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->gestor, 'sanctum');
});

function terIniciarApi($prueba, string $rutaUuid, array $extra = [])
{
    return $prueba->postJson('/api/v1/rutas/jornadas', $extra + [
        'ruta_uuid' => $rutaUuid, 'aviso_privacidad_version' => 'v1', 'acepta_aviso_privacidad' => true,
        'latitud' => 0.0, 'longitud' => TER_LNG, 'precision_metros' => 8,
    ]);
}

it('inicia una jornada con aviso de privacidad aceptado y solo permite UNA abierta por usuario', function () {
    $r = terIniciarApi($this, $this->ruta->uuid)->assertCreated()
        ->assertJsonPath('data.estado', 'abierta')
        ->assertJsonPath('data.aviso_privacidad_version', 'v1')
        ->assertJsonPath('data.gestor_uuid', $this->gestor->uuid);

    expect($r->json('data'))->not->toHaveKey('id');

    // Segunda jornada (aunque sea en otra ruta) ⇒ 409.
    $otra = terRutaConCorredor($this->sucursal, $this->gestor);
    terIniciarApi($this, $otra->uuid)->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.jornada_abierta_existente');

    // El índice único parcial también lo garantiza en la base de datos.
    $j = JornadaCampo::query()->sole();
    expect(fn () => DB::transaction(fn () => DB::table('jornadas_campo')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'usuario_id' => $this->gestor->id, 'ruta_id' => $otra->id,
        'sucursal_id' => $this->sucursal->id, 'estado' => 'abierta', 'inicio_en' => now(), 'aviso_privacidad_version' => 'v1',
        'aviso_aceptado_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);

    $this->getJson('/api/v1/rutas/jornadas/actual')->assertOk()->assertJsonPath('data.uuid', $j->uuid);
});

it('exige aceptar el aviso y la versión vigente configurada', function () {
    terIniciarApi($this, $this->ruta->uuid, ['acepta_aviso_privacidad' => false])->assertUnprocessable();

    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.aviso_privacidad.version_vigente', TipoConfiguracion::Texto, 'v2');
    terIniciarApi($this, $this->ruta->uuid)->assertUnprocessable()->assertJsonPath('error.codigo', 'rutas.aviso_desactualizado');
    terIniciarApi($this, $this->ruta->uuid, ['aviso_privacidad_version' => 'v2'])->assertCreated();
});

it('no permite iniciar fuera del horario de operación ni en una ruta no asignada', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 02:00:00', 'UTC')); // 20:00 local
    terIniciarApi($this, $this->ruta->uuid)->assertUnprocessable()->assertJsonPath('error.codigo', 'rutas.fuera_de_horario');

    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC'));
    $ajena = terRutaConCorredor($this->sucursal);
    terIniciarApi($this, $ajena->uuid)->assertForbidden()->assertJsonPath('error.codigo', 'rutas.no_asignado_a_ruta');
});

it('sin horario configurado niega el rastreo salvo política explícita', function () {
    DB::table('horarios_operacion')->delete();
    terIniciarApi($this, $this->ruta->uuid)->assertUnprocessable()->assertJsonPath('error.codigo', 'rutas.fuera_de_horario');

    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.rastreo.permitir_sin_horario', TipoConfiguracion::Booleano, true);
    terIniciarApi($this, $this->ruta->uuid)->assertCreated();
});

it('ingesta puntos por lote de forma idempotente y deduplica reenvíos con otra clave', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(3));
    $cuerpo = ['lote' => (string) Str::uuid7(), 'puntos' => [terPunto(0.0001, 1), terPunto(0.0002, 2, 12, ['bateria' => 80, 'velocidad' => 1.5])]];
    $url = "/api/v1/rutas/jornadas/{$jornada->uuid}/puntos";

    $this->postJson($url, $cuerpo)->assertStatus(428);

    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'lote-1'])->assertCreated()
        ->assertJsonPath('data.aceptados', 2)->assertJsonPath('data.duplicados', 0)
        ->assertJsonPath('data.evaluacion', 'sincrona')->assertJsonPath('data.estado_geocerca', 'dentro');

    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'lote-1'])->assertOk()->assertJsonPath('data.aceptados', 2);
    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'lote-2'])->assertCreated()
        ->assertJsonPath('data.aceptados', 0)->assertJsonPath('data.duplicados', 2);
    $this->postJson($url, ['puntos' => [terPunto(0.0003, 2.5)]], ['Idempotency-Key' => 'lote-1'])->assertConflict();

    $fila = DB::selectOne('SELECT count(*) n, min(recibido_en) r, bool_and(evaluado_en IS NOT NULL) e FROM puntos_rastreo WHERE jornada_id = ?', [$jornada->id]);
    expect((int) $fila->n)->toBe(2)
        ->and($fila->e)->toBeTrue()
        ->and($jornada->refresh()->puntos_registrados)->toBe(2)
        ->and($jornada->ultimo_punto_en->equalTo(CarbonImmutable::parse(TER_AHORA)->addMinutes(2)))->toBeTrue();
});

it('rechaza puntos fuera de la jornada abierta o fuera del horario (sin rastreo fuera de jornada)', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    $url = "/api/v1/rutas/jornadas/{$jornada->uuid}/puntos";
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 02:00:00', 'UTC')); // 20:00 local

    $r = $this->postJson($url, ['puntos' => [
        terPunto(0.0, -10),                                   // antes del inicio de la jornada
        terPunto(0.0, 5),                                     // válido (10:05 local)
        ['latitud' => 0, 'longitud' => TER_LNG, 'capturado_en' => '2026-12-11T01:30:00Z'], // 19:30 local: fuera de horario
        terPunto(0.0, 60 * 24),                               // futuro respecto al servidor
    ]], ['Idempotency-Key' => 'k1'])->assertCreated();

    expect($r->json('data.aceptados'))->toBe(1)
        ->and(collect($r->json('data.rechazados'))->pluck('codigo', 'indice')->all())
        ->toBe([0 => 'fuera_de_jornada', 2 => 'fuera_de_horario', 3 => 'fecha_futura'])
        ->and($r->json('data.rechazados.0.detalle'))->toBe('antes_de_jornada')
        ->and($r->json('data.rechazados.2.motivo'))->toMatch('/futuro/');

    app(ServicioJornadas::class)->cerrar($jornada, $this->gestor);

    // Jornada cerrada: solo puntos offline capturados durante la jornada (dentro de la gracia de sincronización).
    $r2 = $this->postJson($url, ['puntos' => [terPunto(0.0001, 6), terPunto(0.0001, 7, 10, ['offline' => true])]], ['Idempotency-Key' => 'k2'])->assertCreated();
    expect($r2->json('data.aceptados'))->toBe(1)->and($r2->json('data.rechazados.0.codigo'))->toBe('fuera_de_jornada')
        ->and($r2->json('data.rechazados.0.detalle'))->toBe('jornada_cerrada');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-13 02:00:00', 'UTC'));
    $this->postJson($url, ['puntos' => [terPunto(0.0001, 8, 10, ['offline' => true])]], ['Idempotency-Key' => 'k3'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.jornada_no_abierta');
});

it('solo el gestor de la jornada puede enviar su rastreo', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    $otro = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->actingAs($otro, 'sanctum');

    $this->postJson("/api/v1/rutas/jornadas/{$jornada->uuid}/puntos", ['puntos' => [terPunto(0, 1)]], ['Idempotency-Key' => 'x'])
        ->assertForbidden()->assertJsonPath('error.codigo', 'rutas.jornada_ajena');
});

it('lotes grandes se evalúan en la cola geolocalizacion', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'rutas.rastreo.lote_sincrono_max', TipoConfiguracion::Entero, 2);
    Queue::fake();
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(4));

    $this->postJson("/api/v1/rutas/jornadas/{$jornada->uuid}/puntos", ['puntos' => [terPunto(0, 1), terPunto(0, 2), terPunto(0, 3)]], ['Idempotency-Key' => 'g'])
        ->assertCreated()->assertJsonPath('data.evaluacion', 'en_cola');

    Queue::assertPushedOn('geolocalizacion', EvaluarPuntosJornada::class);
    expect(DB::table('puntos_rastreo')->whereNull('evaluado_en')->count())->toBe(3);

    // El trabajo evalúa con el contexto de la empresa que transporta.
    (new EvaluarPuntosJornada($this->empresa->id, $jornada->id))->handle(app(EvaluadorRastreo::class));
    expect(DB::table('puntos_rastreo')->whereNull('evaluado_en')->count())->toBe(0);
});

it('cierra la jornada propia; un supervisor puede cerrar la de su equipo solo con motivo', function () {
    $jornada = terIniciarJornada($this->gestor, $this->ruta);
    $supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $this->actingAs($supervisor, 'sanctum');

    $this->postJson("/api/v1/rutas/jornadas/{$jornada->uuid}/cerrar", [])->assertUnprocessable()
        ->assertJsonPath('error.codigo', 'rutas.motivo_requerido');
    $this->postJson("/api/v1/rutas/jornadas/{$jornada->uuid}/cerrar", ['motivo' => 'Olvidó cerrar'])->assertOk()
        ->assertJsonPath('data.estado', 'cerrada')->assertJsonPath('data.cerrada_por_uuid', $supervisor->uuid);

    $this->actingAs($this->gestor, 'sanctum');
    $this->postJson("/api/v1/rutas/jornadas/{$jornada->uuid}/cerrar", [])->assertStatus(409);
});

it('funciona extremo a extremo con token de dispositivo real (middleware de contexto)', function () {
    $this->withMiddleware();
    olvidarAutenticacion();
    $cabeceras = encabezadosApi($this->gestor, $this->empresa, 'equipo-gestor-1');

    $r = $this->withHeaders($cabeceras)->postJson('/api/v1/rutas/jornadas', [
        'ruta_uuid' => $this->ruta->uuid, 'aviso_privacidad_version' => 'v1', 'acepta_aviso_privacidad' => true,
    ])->assertCreated();
    expect($r->json('data.dispositivo_uuid'))->not->toBeNull();

    CarbonImmutable::setTestNow(CarbonImmutable::parse(TER_AHORA, 'UTC')->addMinutes(2));
    $this->withHeaders($cabeceras + ['Idempotency-Key' => 'tok-1'])
        ->postJson('/api/v1/rutas/jornadas/'.$r->json('data.uuid').'/puntos', ['puntos' => [terPunto(0, 1)]])
        ->assertCreated()->assertJsonPath('data.aceptados', 1);

    expect(DB::table('puntos_rastreo')->value('dispositivo_id'))->not->toBeNull();

    // Sin permisos de equipo: no ve posiciones en vivo.
    $this->withHeaders($cabeceras)->getJson('/api/v1/rutas/jornadas/en-vivo')->assertForbidden();
});
