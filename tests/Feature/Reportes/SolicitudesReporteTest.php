<?php

use App\Dominios\Reportes\Enums\EstadoSolicitudReporte as E;
use App\Dominios\Reportes\Enums\FormatoReporte as F;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\MotorReportes;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Dominios\Reportes\Trabajos\GenerarReporte;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reportes\Soporte\DefinicionPrueba;
use Tests\Feature\Reportes\Soporte\EscenarioReportes as R;

const PERMISOS_BASICOS = [Permisos::REPORTE_GASTOS_DETALLADO, Permisos::SOLICITUD_VER_PROPIAS, Permisos::SOLICITUD_DESCARGAR, Permisos::SOLICITUD_CANCELAR];

beforeEach(function () {
    $this->empresa = R::empresa();
    R::compartirConexionReportes();
    R::registrarDefinicion(DefinicionPrueba::class);
    config(['filesystems.default' => 'local']);
    Storage::fake('local');
    $this->usuario = usuarioConPermisos($this->empresa, PERMISOS_BASICOS);
    $this->servicio = app(ServicioSolicitudesReporte::class);
});

it('deduplica solicitudes idénticas activas del mismo usuario', function () {
    Queue::fake();
    $a = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 10], F::Xlsx);
    $b = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 10], F::Xlsx);
    $c = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 11], F::Xlsx);

    expect($b->id)->toBe($a->id)->and($c->id)->not->toBe($a->id)
        ->and(SolicitudReporte::query()->count())->toBe(2);
    Queue::assertPushed(GenerarReporte::class, 2);
    Queue::assertPushedOn('reportes', GenerarReporte::class);
});

it('limita la concurrencia por empresa: el tercer trabajo espera en cola y se despacha al liberarse un cupo', function () {
    Queue::fake();
    config(['corelana.reportes.concurrencia_por_empresa' => 2]);
    $s = collect([1, 2, 3])->map(fn ($n) => $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => $n], F::Xlsx));

    expect($this->servicio->reclamar($s[0]->id))->toBeTrue()
        ->and($this->servicio->reclamar($s[1]->id))->toBeTrue()
        ->and($this->servicio->reclamar($s[2]->id))->toBeFalse()
        ->and($s[2]->fresh()->estado)->toBe(E::EnCola)
        ->and($this->servicio->posicionEnCola($s[2]->fresh()))->toBe(1);

    // Sin cupo no se despacha nada; al fallar uno se despacha el que espera.
    Queue::fake();
    expect($this->servicio->despacharSiguientes())->toBe(0);
    $this->servicio->fallar($s[0]->id, 'x');
    expect($this->servicio->despacharSiguientes())->toBe(1);
    Queue::assertPushed(GenerarReporte::class, fn (GenerarReporte $j) => $j->solicitudId === $s[2]->id && $j->empresaId === $this->empresa->id);

    // Un trabajo con latido vencido no ocupa cupo y se recupera.
    DB::table('solicitudes_reporte')->where('id', $s[1]->id)->update(['latido_en' => now()->subHour()]);
    expect($this->servicio->reclamar($s[2]->id))->toBeTrue()
        ->and($this->servicio->recuperarHuerfanos())->toBe(1)
        ->and($s[1]->fresh()->estado)->toBe(E::EnCola);
});

it('cancela en cola y durante la generación (sin dejar archivo)', function () {
    Queue::fake();
    $enCola = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 5], F::Xlsx);
    expect($this->servicio->cancelar($enCola, $this->usuario)->estado)->toBe(E::Cancelado)
        ->and($this->servicio->reclamar($enCola->id))->toBeFalse();

    config(['corelana.reportes.progreso_cada' => 10]);
    $s = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 100], F::Xlsx);
    $this->servicio->reclamar($s->id);
    $this->servicio->cancelar($s->fresh(), $this->usuario);
    app(MotorReportes::class)->generar($s->fresh());

    expect($s->fresh()->estado)->toBe(E::Cancelado)
        ->and($s->fresh()->archivo_ruta)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(DB::table('historial_estados_reporte')->where('solicitud_id', $s->id)->pluck('estado_nuevo')->all())->toBe(['en_cola', 'procesando', 'cancelado']);
});

it('borra archivos vencidos y marca las solicitudes como expiradas', function () {
    $s = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 5], F::Xlsx)->fresh();
    expect($s->estado)->toBe(E::Completado)->and($s->expira_en->greaterThan(now()->addDays(6)))->toBeTrue();
    Storage::disk('local')->assertExists($s->archivo_ruta);

    expect($this->servicio->limpiarExpirados())->toBe(0);
    CarbonImmutable::setTestNow(now()->addDays(8));
    expect(Artisan::call('corelana:reportes:limpiar-expirados'))->toBe(0);
    CarbonImmutable::setTestNow();

    expect($s->fresh()->estado)->toBe(E::Expirado);
    Storage::disk('local')->assertMissing($s->archivo_ruta);
});

it('descarga con URL firmada temporal tras verificar el permiso', function () {
    $s = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 5], F::Xlsx)->fresh();
    $r = $this->postJson("/api/v1/reportes/solicitudes/{$s->uuid}/enlace", [], encabezadosApi($this->usuario, $this->empresa))->assertOk();
    $url = $r->json('data.url');
    expect($url)->toContain('signature=');
    olvidarAutenticacion();
    app(ContextoEmpresa::class)->limpiar();

    $descarga = $this->get($url)->assertOk();
    expect($descarga->streamedContent())->toBe(Storage::disk('local')->get($s->archivo_ruta));
    $this->get($url.'x')->assertForbidden();

    // Sin el permiso de descarga no se emite el enlace.
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    $sinDescarga = usuarioConPermisos($this->empresa, [Permisos::SOLICITUD_VER_PROPIAS, Permisos::SOLICITUD_VER_TODAS]);
    $this->postJson("/api/v1/reportes/solicitudes/{$s->uuid}/enlace", [], encabezadosApi($sinDescarga, $this->empresa))->assertForbidden();
});

it('aísla las solicitudes por empresa y por usuario', function () {
    $s = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 2], F::Xlsx);
    $otro = usuarioConPermisos($this->empresa, PERMISOS_BASICOS);
    $this->getJson("/api/v1/reportes/solicitudes/{$s->uuid}", encabezadosApi($otro, $this->empresa))->assertNotFound();
    olvidarAutenticacion();

    $empresaB = R::empresa();
    $usuarioB = usuarioConPermisos($empresaB, array_merge(PERMISOS_BASICOS, [Permisos::SOLICITUD_VER_TODAS]));
    $this->getJson("/api/v1/reportes/solicitudes/{$s->uuid}", encabezadosApi($usuarioB, $empresaB))->assertNotFound();
    $this->getJson('/api/v1/reportes/solicitudes?todas=1', encabezadosApi($usuarioB, $empresaB))->assertOk()->assertJsonCount(0, 'data');
});

it('expone el progreso con ETag y caché corta', function () {
    Queue::fake();
    $s = $this->servicio->solicitar($this->usuario, 'prueba_series', ['filas' => 2], F::Xlsx);
    $r = $this->getJson("/api/v1/reportes/solicitudes/{$s->uuid}/progreso", encabezadosApi($this->usuario, $this->empresa))
        ->assertOk()->assertJsonPath('data.estado', 'en_cola')->assertJsonPath('data.posicion_en_cola', 1);
    expect($r->headers->get('Cache-Control'))->toContain('max-age=2');
    $this->getJson("/api/v1/reportes/solicitudes/{$s->uuid}/progreso", encabezadosApi($this->usuario, $this->empresa) + ['If-None-Match' => $r->headers->get('ETag')])->assertStatus(304);
});

it('exige el permiso del tipo de reporte para solicitar y responde 202', function () {
    $sin = usuarioConPermisos($this->empresa, [Permisos::SOLICITUD_VER_PROPIAS]);
    $this->postJson('/api/v1/reportes/solicitudes', ['tipo' => 'prueba_series', 'formato' => 'xlsx', 'parametros' => ['filas' => 2]], encabezadosApi($sin, $this->empresa))->assertForbidden();
    olvidarAutenticacion();

    Queue::fake();
    $this->postJson('/api/v1/reportes/solicitudes', ['tipo' => 'prueba_series', 'formato' => 'xlsx', 'parametros' => ['filas' => 2]], encabezadosApi($this->usuario, $this->empresa))
        ->assertStatus(202)->assertJsonPath('data.estado', 'en_cola')->assertJsonMissingPath('data.id');
    $this->postJson('/api/v1/reportes/solicitudes', ['tipo' => 'prueba_series', 'formato' => 'xlsx', 'parametros' => ['filas' => -1]], encabezadosApi($this->usuario, $this->empresa))->assertUnprocessable();
    $this->getJson('/api/v1/reportes/tipos', encabezadosApi($this->usuario, $this->empresa))->assertOk()
        ->assertJsonFragment(['clave' => 'prueba_series'])->assertJsonMissing(['clave' => 'saldos_lendus']);
});
