<?php

use App\Dominios\Rutas\Permisos as P;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Domicilio del cliente en (0, TER_LNG). Radio de visita de la ruta: 150 m (por omisión).
 * Δlat 0.001° = 110.57 m (dentro) ; 0.002° = 221.15 m (fuera). Valores a mano (ver escenario).
 */

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor, 'ruta' => $this->ruta] = terEscenario();
    ['cliente' => $this->cliente] = terClienteConDomicilio($this->sucursal, 0.0, TER_LNG);
    $this->jornada = terIniciarJornada($this->gestor, $this->ruta);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->gestor, 'sanctum');
});

function visCuerpo($t, array $extra = []): array
{
    return $extra + [
        'uuid' => (string) Str::uuid7(), 'resultado' => 'contactado', 'jornada_uuid' => $t->jornada->uuid, 'ruta_uuid' => $t->ruta->uuid,
        'cliente_uuid' => $t->cliente->uuid, 'latitud' => 0.001, 'longitud' => TER_LNG, 'precision_metros' => 8,
        'capturado_en' => CarbonImmutable::now()->subMinute()->toIso8601String(),
    ];
}

it('valida la distancia contra el domicilio del cliente (dentro, fuera y sin referencia)', function () {
    $dentro = $this->postJson('/api/v1/rutas/visitas', visCuerpo($this))->assertCreated();
    expect($dentro->json('data.validacion_ubicacion'))->toBe('dentro_radio')
        ->and((float) $dentro->json('data.distancia_domicilio_metros'))->toEqualWithDelta(110.57, 0.05);

    $fuera = $this->postJson('/api/v1/rutas/visitas', visCuerpo($this, ['latitud' => 0.002]))->assertCreated();
    expect($fuera->json('data.validacion_ubicacion'))->toBe('fuera_radio')
        ->and((float) $fuera->json('data.distancia_domicilio_metros'))->toEqualWithDelta(221.15, 0.05);

    $sinRef = $this->postJson('/api/v1/rutas/visitas', visCuerpo($this, ['cliente_uuid' => null]))->assertCreated();
    expect($sinRef->json('data.validacion_ubicacion'))->toBe('sin_referencia');

    $sinUbic = $this->postJson('/api/v1/rutas/visitas', visCuerpo($this, ['latitud' => null, 'longitud' => null]))->assertCreated();
    expect($sinUbic->json('data.validacion_ubicacion'))->toBe('sin_ubicacion');

    $evento = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'rutas.visita_registrada')->orderBy('id')->value('carga'), true);
    expect($evento['cliente_uuid'])->toBe($this->cliente->uuid)->and($evento['validacion_ubicacion'])->toBe('dentro_radio');
});

it('es idempotente por el uuid del dispositivo (offline) y protege uuids ajenos', function () {
    $cuerpo = visCuerpo($this, ['offline' => true, 'capturado_en' => CarbonImmutable::now()->subHours(2)->toIso8601String()]);
    $this->postJson('/api/v1/rutas/visitas', $cuerpo)->assertCreated()->assertJsonPath('data.offline', true);
    $this->postJson('/api/v1/rutas/visitas', $cuerpo)->assertOk();
    expect(DB::table('visitas_campo')->count())->toBe(1);

    $otro = usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal);
    $this->actingAs($otro, 'sanctum')->postJson('/api/v1/rutas/visitas', [...$cuerpo, 'jornada_uuid' => null])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'rutas.uuid_en_uso');
});

it('una visita planeada por el supervisor pasa a realizada con el mismo uuid', function () {
    $supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $plan = $this->actingAs($supervisor, 'sanctum')->postJson('/api/v1/rutas/visitas/planeadas', [
        'gestor_uuid' => $this->gestor->uuid, 'ruta_uuid' => $this->ruta->uuid, 'cliente_uuid' => $this->cliente->uuid,
        'programada_para' => '2026-12-10', 'referencia_tipo' => 'credito', 'referencia_id' => 77,
    ])->assertCreated()->assertJsonPath('data.estado', 'planeada');

    $r = $this->actingAs($this->gestor, 'sanctum')->postJson('/api/v1/rutas/visitas', visCuerpo($this, ['uuid' => $plan->json('data.uuid'), 'resultado' => 'promesa_pago']))
        ->assertCreated()->assertJsonPath('data.estado', 'realizada')->assertJsonPath('data.referencia.id', 77);
    expect($r->json('data.uuid'))->toBe($plan->json('data.uuid'));
});

it('sube evidencias con hash, deduplica y entrega URL temporal auditada', function () {
    Storage::fake('local');
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (string $ruta, $expira) => 'https://archivos.test/'.$ruta.'?exp='.$expira->getTimestamp());
    $visita = $this->postJson('/api/v1/rutas/visitas', visCuerpo($this))->assertCreated()->json('data.uuid');
    $archivo = UploadedFile::fake()->createWithContent('fachada.jpg', 'contenido-jpeg-de-prueba');

    $r = $this->post("/api/v1/rutas/visitas/{$visita}/evidencias", ['archivo' => $archivo, 'tipo' => 'foto', 'latitud' => 0.001, 'longitud' => TER_LNG], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.hash_sha256', hash('sha256', 'contenido-jpeg-de-prueba'));
    $this->post("/api/v1/rutas/visitas/{$visita}/evidencias", ['archivo' => UploadedFile::fake()->createWithContent('otra.jpg', 'contenido-jpeg-de-prueba')], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.uuid', $r->json('data.uuid'));

    $ruta = (string) DB::table('evidencias')->value('ruta');
    expect($ruta)->toStartWith('empresas/'.$this->empresa->uuid.'/')
        ->and(Storage::disk('local')->exists($ruta))->toBeTrue()
        ->and(fn () => DB::transaction(fn () => DB::table('evidencias')->update(['mime' => 'x'])))->toThrow(QueryException::class);

    $url = $this->getJson('/api/v1/rutas/evidencias/'.$r->json('data.uuid').'/url')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    expect($url->json('data.url'))->toStartWith('https://archivos.test/empresas/')
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'rutas.evidencia.descargada')->count())->toBe(1);

    // Otro gestor no la ve; un supervisor de la sucursal sí.
    $this->actingAs(usuarioConPermisos($this->empresa, terPermisosGestor(), $this->sucursal), 'sanctum')
        ->getJson('/api/v1/rutas/evidencias/'.$r->json('data.uuid').'/url')->assertForbidden();
    $this->actingAs(usuarioConPermisos($this->empresa, [P::EVIDENCIA_VER], $this->sucursal), 'sanctum')
        ->getJson('/api/v1/rutas/evidencias/'.$r->json('data.uuid').'/url')->assertOk();
});
