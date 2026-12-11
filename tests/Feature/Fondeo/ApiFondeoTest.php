<?php

use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Permisos;
use App\Dominios\Fondeo\Servicios\ServicioFuentesFondeo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Fondeo\Soporte\EscenarioFondeo as E;

/*
 * API v1 de Fondeo con el Autorizador REAL (permisos + ámbito + límites). La mayoría de las pruebas omite
 * el middleware de contexto (probado en Seguridad) y fija ContextoEmpresa; las últimas recorren la pila
 * completa con token Sanctum de dispositivo.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    $this->todos = array_keys(Permisos::definiciones());
    $this->tesorero = usuarioConPermisos($this->empresa, $this->todos);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->empresa->id);
    $this->actingAs($this->tesorero, 'sanctum');
});

function cuerpoFuente(array $extra = []): array
{
    return array_merge([
        'clave' => 'NAFIN-01',
        'nombre' => 'Nacional Financiera',
        'tipo' => 'programa_gubernamental',
        'tasa_pasiva_anual' => '0.105',
        'comision_disposicion' => '0.005',
        'garantia_requerida' => 'cartera_cedida',
        'aforo' => '1.20',
        'monto_maximo_credito' => '80000.00',
    ], $extra);
}

function cuerpoDisposicion(array $extra = []): array
{
    return array_merge([
        'monto' => '120000.00',
        'fecha_disposicion' => '2026-01-15',
        'plazo' => 3,
        'frecuencia' => 'mensual',
        'metodo_amortizacion' => 'capital_constante',
        'convencion_dias' => '30_360',
        'tasa_anual' => '0.12',
        'cuenta_contable_banco' => '1.1.02',
    ], $extra);
}

it('registra una fuente de forma idempotente, sin ids internos y con criterios por uuid', function () {
    $producto = ProductoCrediticio::factory()->create();
    $cuerpo = cuerpoFuente(['productos' => [$producto->uuid]]);

    $this->postJson('/api/v1/fondeo/fuentes', $cuerpo)->assertStatus(428);
    $r1 = $this->postJson('/api/v1/fondeo/fuentes', $cuerpo, ['Idempotency-Key' => 'f-1'])
        ->assertCreated()
        ->assertJsonPath('data.condiciones.tasa_pasiva_anual', '0.105000000000')
        ->assertJsonPath('data.elegibilidad.productos', [$producto->uuid])
        ->assertJsonPath('data.elegibilidad.monto_maximo_credito', '80000.00');
    $r2 = $this->postJson('/api/v1/fondeo/fuentes', $cuerpo, ['Idempotency-Key' => 'f-1'])->assertOk();

    expect($r2->json('data.uuid'))->toBe($r1->json('data.uuid'))
        ->and($r1->json('data'))->not->toHaveKey('id')
        ->and(FuenteFondeo::query()->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'fondeo.fuente.crear')->count())->toBe(1);

    $this->postJson('/api/v1/fondeo/fuentes', cuerpoFuente(['nombre' => 'Otro']), ['Idempotency-Key' => 'f-1'])->assertConflict();
});

it('rechaza montos y tasas enviados como números JSON (float)', function () {
    $this->postJson('/api/v1/fondeo/fuentes', cuerpoFuente(['tasa_pasiva_anual' => 0.105]), ['Idempotency-Key' => 'f-2'])
        ->assertUnprocessable()->assertJsonValidationErrors('tasa_pasiva_anual');

    $linea = E::linea();
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(['monto' => 120000.5]), ['Idempotency-Key' => 'd-f'])
        ->assertUnprocessable()->assertJsonValidationErrors('monto');
    $this->postJson('/api/v1/fondeo/elegibilidad', ['monto' => 1500])->assertUnprocessable();

    expect(DisposicionFondeo::query()->count())->toBe(0);
});

it('registra una disposición idempotente con su calendario y el pago al fondeador', function () {
    $linea = E::linea(['monto_autorizado' => '200000.00']);

    $r1 = $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'd-1'])
        ->assertCreated()
        ->assertJsonPath('data.saldo_capital', '120000.00')
        ->assertJsonPath('data.calendario.0.interes', '1200.00')
        ->assertJsonPath('data.calendario.2.interes', '400.00');
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'd-1'])
        ->assertOk()->assertJsonPath('data.uuid', $r1->json('data.uuid'));
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(['monto' => '1.00']), ['Idempotency-Key' => 'd-1'])->assertConflict();

    expect(DisposicionFondeo::query()->count())->toBe(1)
        ->and((string) $linea->refresh()->monto_disponible)->toBe('80000.00');

    // Segunda disposición que excede el disponible: 409 de negocio.
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(['monto' => '80000.01']), ['Idempotency-Key' => 'd-2'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'fondeo.disponible_insuficiente');

    $uuid = $r1->json('data.uuid');
    $this->postJson("/api/v1/fondeo/disposiciones/{$uuid}/pagos", ['fecha_pago' => '2026-02-15', 'capital' => '40000.00', 'interes' => '1200.00'], ['Idempotency-Key' => 'p-1'])
        ->assertCreated()->assertJsonPath('data.interes_devengado_aplicado', '1200.00');
    $this->getJson("/api/v1/fondeo/disposiciones/{$uuid}")->assertOk()
        ->assertJsonPath('data.saldo_capital', '80000.00')
        ->assertJsonPath('data.calendario.0.estado', 'pagada');
    $this->getJson("/api/v1/fondeo/disposiciones/{$uuid}/pagos")->assertOk()->assertJsonCount(1, 'data')->assertJsonStructure(['data', 'links', 'meta']);
});

it('evalúa la elegibilidad y la exposición por API', function () {
    $fuente = app(ServicioFuentesFondeo::class)->crear(['clave' => 'PROPIO', 'nombre' => 'Capital', 'tipo' => 'capital_propio', 'monto_maximo_credito' => '10000.00']);

    $this->postJson('/api/v1/fondeo/elegibilidad', ['monto' => '5000.00'])->assertOk()
        ->assertJsonPath('data.0.elegible', true)->assertJsonPath('data.0.fuente_uuid', $fuente->uuid);
    $this->postJson('/api/v1/fondeo/elegibilidad', ['monto' => '15000.00', 'solo_elegibles' => true])->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/fondeo/exposicion')->assertOk()->assertJsonPath('meta.cartera_asignada_total', '0.00');
});

it('niega cada acción sin su permiso (Autorizador real) y no deja rastro', function () {
    $lector = usuarioConPermisos($this->empresa, [Permisos::FUENTE_VER, Permisos::LINEA_VER]);
    $this->actingAs($lector, 'sanctum');
    $linea = E::linea();

    $this->getJson('/api/v1/fondeo/fuentes')->assertOk();
    $this->postJson('/api/v1/fondeo/fuentes', cuerpoFuente(), ['Idempotency-Key' => 'n-1'])->assertForbidden();
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'n-2'])->assertForbidden();
    $this->postJson("/api/v1/fondeo/fuentes/{$linea->fuente->uuid}/estado", ['estado' => 'suspendida', 'motivo' => 'Prueba de permiso'])->assertForbidden();
    $this->getJson('/api/v1/fondeo/exposicion')->assertForbidden();
    $this->postJson('/api/v1/fondeo/devengos', ['fecha' => '2026-02-01'])->assertForbidden();
    $this->postJson('/api/v1/fondeo/reglas-contables/instalar')->assertForbidden();

    expect(FuenteFondeo::query()->count())->toBe(1)->and(DisposicionFondeo::query()->count())->toBe(0);
});

it('exige límite de autorización por monto para disponer cuando el permiso es por_monto', function () {
    sincronizarPermisos();
    $operador = usuarioConPermisos($this->empresa, [Permisos::DISPOSICION_REGISTRAR]);
    $this->actingAs($operador, 'sanctum');
    $linea = E::linea();

    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'm-1'])
        ->assertForbidden();

    DB::table('limites_autorizacion')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id,
        'permission_id' => DB::table('permissions')->where('name', Permisos::DISPOSICION_REGISTRAR)->where('guard_name', Permiso::GUARD)->value('id'),
        'usuario_id' => $operador->id, 'monto_maximo' => '100000.00', 'moneda' => 'MXN', 'activo' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'm-2'])
        ->assertForbidden();
    $this->postJson("/api/v1/fondeo/lineas/{$linea->uuid}/disposiciones", cuerpoDisposicion(['monto' => '90000.00']), ['Idempotency-Key' => 'm-3'])
        ->assertCreated();
});

it('aísla por empresa: una fuente o línea de otra empresa responde 404', function () {
    $otra = Empresa::factory()->create();
    [$fuenteAjena, $lineaAjena] = enEmpresa($otra, function () {
        $l = LineaFondeo::factory()->create();

        return [$l->fuente, $l];
    });
    app(ContextoEmpresa::class)->establecer($this->empresa->id);

    $this->getJson("/api/v1/fondeo/fuentes/{$fuenteAjena->uuid}")->assertNotFound();
    $this->getJson("/api/v1/fondeo/lineas/{$lineaAjena->uuid}")->assertNotFound();
    $this->postJson("/api/v1/fondeo/lineas/{$lineaAjena->uuid}/disposiciones", cuerpoDisposicion(), ['Idempotency-Key' => 'x-1'])->assertNotFound();
    $this->getJson('/api/v1/fondeo/fuentes/no-es-uuid')->assertNotFound();
    expect(collect($this->getJson('/api/v1/fondeo/fuentes')->json('data'))->pluck('uuid')->all())->not->toContain($fuenteAjena->uuid);
});

it('funciona con la pila completa (token de dispositivo y middleware de contexto)', function () {
    $this->withMiddleware();
    olvidarAutenticacion();
    E::linea();
    $lector = usuarioConPermisos($this->empresa, [Permisos::FUENTE_VER]);

    $this->withHeaders(encabezadosApi($lector, $this->empresa))->getJson('/api/v1/fondeo/fuentes')->assertOk()->assertJsonCount(1, 'data');
    olvidarAutenticacion();
    $this->withHeaders(encabezadosApi($lector, $this->empresa))->getJson('/api/v1/fondeo/lineas')->assertForbidden();
    olvidarAutenticacion();
    $this->getJson('/api/v1/fondeo/fuentes', ['Authorization' => ''])->assertUnauthorized();
});
