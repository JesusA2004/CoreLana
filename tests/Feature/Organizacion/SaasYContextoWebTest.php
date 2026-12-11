<?php

use App\Dominios\Organizacion\Acciones\CrearTiposNodoBase;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioSuscripcion;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

function crearPlan(string $clave, array $modulos, array $limites): int
{
    $id = DB::table('planes')->insertGetId(['uuid' => (string) Str::uuid7(), 'clave' => $clave, 'nombre' => $clave, 'created_at' => now(), 'updated_at' => now()]);

    foreach ($modulos as $m) {
        DB::table('modulos_plan')->insert(['plan_id' => $id, 'modulo' => $m]);
    }

    foreach ($limites as $recurso => $max) {
        DB::table('limites_plan')->insert(['plan_id' => $id, 'recurso' => $recurso, 'maximo' => $max]);
    }

    return $id;
}

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->saas = app(ServicioSuscripcion::class);
});

it('empresa sin suscripción opera sin límites (plan interno)', function () {
    expect($this->saas->permiteOperar($this->empresa->id))->toBeTrue()
        ->and($this->saas->moduloActivo($this->empresa->id, 'cobranza'))->toBeTrue()
        ->and($this->saas->limite($this->empresa->id, 'sucursales'))->toBeNull();
});

it('aplica módulos y límites del plan vigente; la configuración de empresa prevalece', function () {
    $plan = crearPlan('basico', ['caja'], ['sucursales' => 1]);
    DB::table('suscripciones')->insert(['uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'plan_id' => $plan,
        'estado' => 'activa', 'vigente_desde' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]);

    expect($this->saas->moduloActivo($this->empresa->id, 'caja'))->toBeTrue()
        ->and($this->saas->moduloActivo($this->empresa->id, 'cobranza'))->toBeFalse()
        ->and($this->saas->limite($this->empresa->id, 'sucursales'))->toBe(1);

    sincronizarPermisos();
    $admin = usuarioConPermisos($this->empresa, ['organizacion.sucursal.crear']);
    $h = encabezadosApi($admin, $this->empresa);
    $this->withHeaders($h)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S1', 'nombre' => 'Una'])->assertCreated();
    $this->withHeaders($h)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S2', 'nombre' => 'Dos'])->assertStatus(422);

    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'saas.limite.sucursales', TipoConfiguracion::Entero, 5);
    $this->withHeaders($h)->postJson('/api/v1/organizacion/sucursales', ['codigo' => 'S2', 'nombre' => 'Dos'])->assertCreated();

    DB::table('modulos_empresa')->insert(['empresa_id' => $this->empresa->id, 'modulo' => 'cobranza', 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
    expect($this->saas->moduloActivo($this->empresa->id, 'cobranza'))->toBeTrue()
        ->and($this->saas->moduloActivo($this->empresa->id, 'caja'))->toBeFalse();
});

it('configuraciones tipadas: valida tipo, guarda decimales como cadena y audita', function () {
    $conf = app(ServicioConfiguracion::class);
    $conf->establecer($this->empresa->id, 'caja.tope_efectivo', TipoConfiguracion::Decimal, '1500.50');

    expect($conf->obtener($this->empresa->id, 'caja.tope_efectivo'))->toBeInstanceOf(BigDecimal::class)
        ->and((string) $conf->obtener($this->empresa->id, 'caja.tope_efectivo'))->toBe('1500.50')
        ->and(DB::table('configuraciones')->value('valor'))->toBe('"1500.50"')
        ->and(fn () => $conf->establecer($this->empresa->id, 'caja.x', TipoConfiguracion::Entero, '3'))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'organizacion.configuracion.editada')->count())->toBe(1);
});

it('crea los tipos de nodo base de forma idempotente', function () {
    app(ContextoEmpresa::class)->establecer($this->empresa->id);

    expect(app(CrearTiposNodoBase::class)->ejecutar())->toBe(7)
        ->and(app(CrearTiposNodoBase::class)->ejecutar())->toBe(0)
        ->and(TipoNodo::query()->where('es_movil', true)->pluck('clave')->sort()->values()->all())->toBe(['movil', 'ruta_cobranza']);
});

it('web: fija la empresa activa validada y permite cambiarla solo a empresas asignadas', function () {
    $otra = Empresa::factory()->create();
    $ajena = Empresa::factory()->create();
    $u = User::factory()->create();
    asignarAmbito($u, $this->empresa);
    asignarAmbito($u, $otra);

    Route::middleware(['web', 'auth', EstablecerContextoEmpresa::class])
        ->get('/_prueba/contexto', fn () => ['empresa' => app(ContextoEmpresa::class)->id()]);

    $primera = $this->actingAs($u)->get('/_prueba/contexto')->assertOk()->json('empresa');
    expect([$this->empresa->id, $otra->id])->toContain($primera);

    $this->post('/empresa-activa', ['empresa' => $otra->uuid])->assertRedirect();
    $this->get('/_prueba/contexto')->assertJsonPath('empresa', $otra->id);

    $this->postJson('/empresa-activa', ['empresa' => $ajena->uuid])->assertForbidden();
    $this->get('/_prueba/contexto')->assertJsonPath('empresa', $otra->id);

    // Si pierde la asignación, la sesión ya no puede usar esa empresa.
    DB::table('asignaciones_organizacionales')->where('usuario_id', $u->id)->where('empresa_id', $otra->id)->update(['activa' => false]);
    $this->get('/_prueba/contexto')->assertJsonPath('empresa', $this->empresa->id);
});

it('web: un usuario sin empresas no obtiene contexto', function () {
    $u = User::factory()->create();
    Route::middleware(['web', 'auth', EstablecerContextoEmpresa::class])->get('/_prueba/contexto2', fn () => 'ok');

    $this->actingAs($u)->getJson('/_prueba/contexto2')->assertForbidden()->assertJsonPath('error.codigo', 'sin_empresa');
    expect(Sucursal::query()->getModel())->toBeInstanceOf(Sucursal::class);
});
