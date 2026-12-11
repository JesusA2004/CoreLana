<?php

use App\Dominios\Reportes\Modelos\EquivalenciaLendus;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioKpi;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Reportes\Soporte\DefinicionPrueba;
use Tests\Feature\Reportes\Soporte\EscenarioReportes as R;

beforeEach(function () {
    $this->empresa = R::empresa();
    R::registrarDefinicion(DefinicionPrueba::class);
});

it('guarda vistas privadas y compartidas validadas contra el catálogo; los layouts Lendus son fijos', function () {
    $u = usuarioConPermisos($this->empresa, [Permisos::VISTA_VER, Permisos::VISTA_GESTIONAR_PROPIAS, Permisos::REPORTE_GASTOS_DETALLADO, Permisos::REPORTE_GASTOS_LENDUS]);
    $h = encabezadosApi($u, $this->empresa);
    $config = ['columnas' => ['sucursal', ['clave' => 'monto', 'titulo' => 'Importe', 'formato' => 'moneda']], 'agrupar' => ['sucursal'], 'pdf' => ['orientacion' => 'vertical']];

    $this->postJson('/api/v1/reportes/vistas', ['tipo_reporte' => 'prueba_series', 'nombre' => 'Por sucursal', 'configuracion' => $config], $h)->assertCreated()->assertJsonPath('data.compartida', false);
    $this->postJson('/api/v1/reportes/vistas', ['tipo_reporte' => 'prueba_series', 'nombre' => 'Mala', 'configuracion' => ['columnas' => ['inexistente']]], $h)->assertUnprocessable();
    $this->postJson('/api/v1/reportes/vistas', ['tipo_reporte' => 'gastos_lendus', 'nombre' => 'X', 'configuracion' => ['columnas' => ['Empleado']]], $h)->assertUnprocessable()->assertJsonPath('error.codigo', 'reportes.layout_fijo');
    // Compartida exige su propio permiso.
    $this->postJson('/api/v1/reportes/vistas', ['tipo_reporte' => 'prueba_series', 'nombre' => 'Empresa', 'compartida' => true, 'configuracion' => $config], $h)->assertForbidden();
    olvidarAutenticacion();

    $otro = usuarioConPermisos($this->empresa, [Permisos::VISTA_VER]);
    $this->getJson('/api/v1/reportes/vistas', encabezadosApi($otro, $this->empresa))->assertOk()->assertJsonCount(0, 'data');
});

it('versiona definiciones KPI: publicar cierra la vigencia anterior y las publicadas son inmutables', function () {
    $u = usuarioConPermisos($this->empresa, [Permisos::KPI_VER, Permisos::KPI_GESTIONAR, Permisos::KPI_PUBLICAR]);
    $h = encabezadosApi($u, $this->empresa);
    $this->postJson('/api/v1/reportes/kpi/instalar-base', [], $h)->assertOk()->assertJsonPath('data.instaladas', 8);

    $v2 = $this->postJson('/api/v1/reportes/kpi', ['clave' => 'recuperacion', 'nombre' => 'Recuperación', 'formula' => 'Σ PAGO', 'parametros' => ['clases_recuperacion' => ['PAGO']], 'vigente_desde' => '2027-01-01'], $h)
        ->assertCreated()->assertJsonPath('data.version', 2)->json('data.uuid');
    $this->postJson("/api/v1/reportes/kpi/{$v2}/publicar", [], $h)->assertOk()->assertJsonPath('data.estado', 'publicada');
    $this->patchJson("/api/v1/reportes/kpi/{$v2}", ['nombre' => 'Otro'], $h)->assertStatus(409);

    $versiones = app(ServicioKpi::class);
    expect($versiones->vigentes(CarbonImmutable::parse('2026-12-31'))['recuperacion'])->toBe(1)
        ->and($versiones->vigentes(CarbonImmutable::parse('2027-01-01'))['recuperacion'])->toBe(2)
        ->and(fn () => DB::transaction(fn () => DB::table('definiciones_kpi')->where('uuid', $v2)->update(['formula' => 'x'])))
        ->toThrow(QueryException::class);
});

it('administra equivalencias Lendus con permiso', function () {
    $u = usuarioConPermisos($this->empresa, [Permisos::EQUIVALENCIA_VER, Permisos::EQUIVALENCIA_GESTIONAR]);
    $h = encabezadosApi($u, $this->empresa);
    $catalogo = EquivalenciaLendus::CATALOGOS[0];
    $this->postJson('/api/v1/reportes/equivalencias', ['catalogo' => $catalogo, 'valor_corelana' => 'vigente', 'valor_lendus' => 'VIGENTE'], $h)->assertCreated();
    $this->getJson("/api/v1/reportes/equivalencias?catalogo={$catalogo}", $h)->assertOk()->assertJsonPath('data.0.valor_lendus', 'VIGENTE');
    olvidarAutenticacion();
    $solo = usuarioConPermisos($this->empresa, [Permisos::EQUIVALENCIA_VER]);
    $this->postJson('/api/v1/reportes/equivalencias', ['catalogo' => $catalogo, 'valor_corelana' => 'x', 'valor_lendus' => 'X'], encabezadosApi($solo, $this->empresa))->assertForbidden();
});
