<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Permisos;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $this->autorizador = E::autorizadorPermisivo();
    app()->instance(Autorizador::class, $this->autorizador);
    $this->usuario = User::factory()->create();
    Sanctum::actingAs($this->usuario, ['*']);

    // El contexto de empresa lo fija el middleware de Seguridad (dispositivo, suscripción),
    // probado en su propio dominio; aquí se fija directamente.
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
});

function contCuerpoPoliza(array $extra = []): array
{
    return array_merge([
        'tipo' => 'diario',
        'fecha_contable' => '2026-03-10',
        'concepto' => 'Reclasificación manual',
        'contabilizar' => true,
        'partidas' => [
            ['cuenta' => '5.3.01', 'cargo' => '450.50', 'descripcion' => 'Papelería'],
            ['cuenta' => '2.3.05', 'abono' => '450.50'],
        ],
    ], $extra);
}

it('lista el catálogo de cuentas verificando el permiso', function () {
    $respuesta = $this->getJson('/api/v1/contabilidad/cuentas?solo_detalle=1')->assertOk();

    expect(collect($respuesta->json('data'))->pluck('codigo'))->toContain('1.2.01')
        ->and(collect($respuesta->json('data'))->pluck('codigo'))->not->toContain('1.2')
        ->and($respuesta->json('data.0'))->not->toHaveKey('id')
        ->and($this->autorizador->verificados)->toBe([Permisos::CATALOGO_VER]);
});

it('crea y contabiliza una póliza manual de forma idempotente', function () {
    $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza())->assertStatus(428);

    $primera = $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(), ['Idempotency-Key' => 'pol-1'])
        ->assertCreated()
        ->assertJsonPath('data.estado', 'contabilizada')
        ->assertJsonPath('data.folio', 'D-2026-000001')
        ->assertJsonPath('data.total_cargos', '450.50')
        ->assertJsonPath('data.partidas.0.cuenta', '5.3.01');

    $segunda = $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(), ['Idempotency-Key' => 'pol-1'])->assertOk();

    expect($segunda->json('data.uuid'))->toBe($primera->json('data.uuid'))
        ->and(Poliza::query()->count())->toBe(1)
        ->and($this->autorizador->verificados)->toContain(Permisos::POLIZA_CREAR, Permisos::POLIZA_CONTABILIZAR);

    // Misma clave con contenido distinto: 409 (docs/api.md, conflicto de idempotencia).
    $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(['concepto' => 'otro']), ['Idempotency-Key' => 'pol-1'])->assertConflict();
});

it('rechaza montos numéricos JSON y pólizas descuadradas sin dejar rastro', function () {
    $numerico = contCuerpoPoliza();
    $numerico['partidas'][0]['cargo'] = 450.5;
    $this->postJson('/api/v1/contabilidad/polizas', $numerico, ['Idempotency-Key' => 'pol-2'])->assertUnprocessable();

    $descuadrada = contCuerpoPoliza();
    $descuadrada['partidas'][1]['abono'] = '450.49';
    $this->postJson('/api/v1/contabilidad/polizas', $descuadrada, ['Idempotency-Key' => 'pol-3'])
        ->assertUnprocessable()
        ->assertJsonPath('codigo', 'contabilidad.poliza_descuadrada');

    expect(Poliza::query()->count())->toBe(0);
});

it('captura en borrador, contabiliza y reversa por API', function () {
    $borrador = $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(['contabilizar' => false]), ['Idempotency-Key' => 'b-1'])
        ->assertCreated()->assertJsonPath('data.estado', 'borrador');
    $uuid = $borrador->json('data.uuid');

    $this->postJson("/api/v1/contabilidad/polizas/{$uuid}/contabilizar", [], ['Idempotency-Key' => 'c-1'])
        ->assertOk()->assertJsonPath('data.estado', 'contabilizada');

    $this->deleteJson("/api/v1/contabilidad/polizas/{$uuid}")->assertUnprocessable();

    $reverso = $this->postJson("/api/v1/contabilidad/polizas/{$uuid}/reversar", ['motivo' => 'Cuenta equivocada', 'fecha_contable' => '2026-03-12'], ['Idempotency-Key' => 'r-1'])
        ->assertCreated()
        ->assertJsonPath('data.tipo', 'reverso')
        ->assertJsonPath('data.poliza_reversada_uuid', $uuid)
        ->assertJsonPath('data.partidas.0.abono', '450.50');

    $this->postJson("/api/v1/contabilidad/polizas/{$uuid}/reversar", ['motivo' => 'Otra vez más'], ['Idempotency-Key' => 'r-2'])
        ->assertUnprocessable();

    $this->getJson("/api/v1/contabilidad/polizas/{$uuid}")
        ->assertOk()
        ->assertJsonPath('data.reversada_por_uuid', $reverso->json('data.uuid'));

    $this->getJson('/api/v1/contabilidad/polizas?estado=contabilizada')->assertOk()->assertJsonCount(2, 'data');
});

it('gestiona el ciclo de periodos por API', function () {
    $periodo = $this->postJson('/api/v1/contabilidad/periodos', ['anio' => 2026, 'mes' => 5])->assertCreated();
    $uuid = $periodo->json('data.uuid');

    $this->postJson("/api/v1/contabilidad/periodos/{$uuid}/iniciar-cierre")->assertOk()->assertJsonPath('data.estado', 'en_cierre');
    $this->postJson("/api/v1/contabilidad/periodos/{$uuid}/cerrar")->assertOk()->assertJsonPath('data.estado', 'cerrado');
    $this->postJson("/api/v1/contabilidad/periodos/{$uuid}/reabrir", ['motivo' => 'corto'])->assertUnprocessable();
    $this->postJson("/api/v1/contabilidad/periodos/{$uuid}/reabrir", ['motivo' => 'Ajuste solicitado por auditoría'])->assertOk()->assertJsonPath('data.estado', 'abierto');
    $this->getJson('/api/v1/contabilidad/periodos?anio=2026')->assertOk()->assertJsonPath('data.0.mes', 5);

    expect($this->autorizador->verificados)->toContain(Permisos::PERIODO_ABRIR, Permisos::PERIODO_CERRAR, Permisos::PERIODO_REABRIR);
});

it('expone balanza, mayor, diario, estados financieros, exportación y conciliación', function () {
    $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(), ['Idempotency-Key' => 'pol-r'])->assertCreated();
    $periodo = PeriodoContable::query()->firstOrFail();

    $this->getJson("/api/v1/contabilidad/reportes/balanza?periodo={$periodo->uuid}")
        ->assertOk()
        ->assertJsonPath('data.totales.cargos', '450.50')
        ->assertJsonPath('data.cuadrada', true);
    $this->getJson('/api/v1/contabilidad/reportes/balanza')->assertUnprocessable();
    $this->getJson('/api/v1/contabilidad/reportes/mayor?cuenta=5.3.01&desde=2026-03-01&hasta=2026-03-31')
        ->assertOk()->assertJsonPath('data.saldo_final', '450.50');
    $this->getJson('/api/v1/contabilidad/reportes/diario?desde=2026-03-01&hasta=2026-03-31')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/contabilidad/reportes/estado-resultados?desde=2026-03-01&hasta=2026-03-31')
        ->assertOk()->assertJsonPath('data.total_gastos', '450.50');
    $this->getJson('/api/v1/contabilidad/reportes/balance-general?fecha=2026-03-31')->assertOk()->assertJsonPath('data.cuadra', true);

    $csv = $this->get("/api/v1/contabilidad/reportes/balanza/exportar?periodo={$periodo->uuid}")->assertOk();
    expect($csv->streamedContent())->toContain('5.3.01')->toContain('TOTALES,,,,,450.50,450.50');

    $this->getJson('/api/v1/contabilidad/conciliacion/saldo-auxiliar?cuenta=1.2.01&tercero_tipo=credito&tercero_uuid=0191e8a0-0000-7000-8000-000000000001')
        ->assertOk()->assertJsonPath('data.saldo', '0.00');

    expect($this->autorizador->verificados)->toContain(
        Permisos::BALANZA_VER, Permisos::MAYOR_VER, Permisos::DIARIO_VER, Permisos::ESTADOS_FINANCIEROS_VER,
        Permisos::BALANZA_EXPORTAR, Permisos::CONCILIACION_VER,
    );
});

it('administra cuentas y consulta reglas por API', function () {
    $this->postJson('/api/v1/contabilidad/cuentas', ['codigo' => '5.3.02', 'nombre' => 'Papelería', 'padre' => '5.3'])
        ->assertCreated()->assertJsonPath('data.nivel', 3)->assertJsonPath('data.codigo_padre', '5.3');

    $uuid = E::cuenta('5.3.02')->uuid;
    $this->patchJson("/api/v1/contabilidad/cuentas/{$uuid}", ['nombre' => 'Papelería y artículos de oficina', 'activa' => false])
        ->assertOk()->assertJsonPath('data.activa', false);

    $reglas = $this->getJson('/api/v1/contabilidad/reglas')->assertOk();
    $pago = collect($reglas->json('data'))->firstWhere('evento', 'pago.aplicado');
    expect($pago['lineas'][0])->toMatchArray(['concepto' => 'capital', 'cargo' => '@medio_pago', 'abono' => '1.2.01']);
});

it('deniega con 403 cuando el Autorizador lo rechaza y no crea nada', function () {
    app()->instance(Autorizador::class, E::autorizadorDenegador());

    $this->getJson('/api/v1/contabilidad/cuentas')->assertForbidden();
    $this->postJson('/api/v1/contabilidad/polizas', contCuerpoPoliza(), ['Idempotency-Key' => 'pol-x'])->assertForbidden();
    $this->getJson('/api/v1/contabilidad/reportes/balanza?desde=2026-01-01&hasta=2026-12-31')->assertForbidden();

    expect(Poliza::query()->count())->toBe(0);
});

it('no expone pólizas de otra empresa', function () {
    $otra = Empresa::factory()->create();
    $ajena = app(ContextoEmpresa::class)->ejecutarEn($otra->id, function () {
        app(InstalarCatalogoBase::class)->ejecutar();

        return app(MotorContabilizacion::class)->contabilizar(E::eventoPago(['capital' => '10.00']));
    });

    $this->getJson("/api/v1/contabilidad/polizas/{$ajena->uuid}")->assertNotFound();
    $this->getJson('/api/v1/contabilidad/polizas')->assertOk()->assertJsonCount(0, 'data');
});
