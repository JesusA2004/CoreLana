<?php

use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos as PermisosCaja;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use Brick\Math\BigDecimal;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| API v1 de Gastos con la pila HTTP completa (token Sanctum ligado a empresa) y el Autorizador REAL.
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    sincronizarPermisos();
    $this->sucursal = E::sucursal();
    $this->otra = E::sucursal();

    $this->ejecutivo = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER, Permisos::GASTO_CREAR, Permisos::GASTO_EDITAR, Permisos::GASTO_SOLICITAR, Permisos::COMPROBANTE_VER, Permisos::COMPROBANTE_SUBIR], $this->sucursal);
    $this->gerente = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER, Permisos::GASTO_AUTORIZAR, Permisos::GASTO_RECHAZAR, Permisos::GASTO_REVERSAR, PermisosCaja::EGRESO_AUTORIZAR, PermisosCaja::SESION_OPERAR_OTRAS], $this->sucursal);
    $this->cajero = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER, Permisos::GASTO_PAGAR, PermisosCaja::EFECTIVO_OPERAR, PermisosCaja::SESION_ABRIR, PermisosCaja::SESION_VER, PermisosCaja::CAJA_VER], $this->sucursal);
    $this->ajeno = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER, Permisos::GASTO_CREAR], $this->otra);

    $limites = app(ConfigurarLimiteAutorizacion::class);
    $limites->ejecutar(Permisos::GASTO_AUTORIZAR, BigDecimal::of('50000.00'), usuario: $this->gerente);
    $limites->ejecutar(PermisosCaja::EGRESO_AUTORIZAR, BigDecimal::of('50000.00'), usuario: $this->gerente);
    $limites->ejecutar(Permisos::GASTO_PAGAR, BigDecimal::of('50000.00'), usuario: $this->cajero);
    $limites->ejecutar(Permisos::GASTO_REVERSAR, BigDecimal::of('50000.00'), usuario: $this->gerente);

    $this->cuerpo = fn (array $extra = []) => $extra + [
        'sucursal' => $this->sucursal->uuid,
        'categoria' => E::categoria('combustible')->uuid,
        'concepto' => 'Gasolina ruta norte',
        'subtotal' => '500.00',
        'iva' => '80.00',
        'fecha_gasto' => '2026-12-10',
        'medio_pago' => 'efectivo_caja',
        'alcance_atribucion' => 'sucursal',
    ];
});

it('recorre alta → solicitud → autorización → pago en efectivo idempotente → reverso', function () {
    $h = encabezadosApi($this->ejecutivo, $this->empresa);
    $alta = $this->withHeaders($h)->postJson('/api/v1/gastos', ($this->cuerpo)())
        ->assertCreated()
        ->assertJsonPath('data.total', '580.00')
        ->assertJsonPath('data.estado', 'borrador')
        ->assertJsonMissingPath('data.id');
    $uuid = $alta->json('data.uuid');

    $this->withHeaders($h)->postJson("/api/v1/gastos/{$uuid}/solicitar")->assertOk()->assertJsonPath('data.estado', 'solicitado');
    $this->withHeaders(encabezadosApi($this->gerente, $this->empresa))->postJson("/api/v1/gastos/{$uuid}/autorizar", ['comentario' => 'ok'])
        ->assertOk()->assertJsonPath('data.estado', 'autorizado');

    // Caja propia del cajero abierta.
    $caja = Caja::factory()->enSucursal($this->sucursal)->create(['fondo_fijo' => '2000.00', 'limite_efectivo' => '10000.00']);
    C::abrir($caja, $this->cajero, '2000.00', $this->gerente);

    $hc = encabezadosApi($this->cajero, $this->empresa);
    $this->withHeaders($hc)->postJson("/api/v1/gastos/{$uuid}/pagar")->assertStatus(428);
    $pago = $this->withHeaders($hc + ['Idempotency-Key' => 'pago-g-1'])->postJson("/api/v1/gastos/{$uuid}/pagar")
        ->assertOk()->assertJsonPath('data.estado', 'pagado');
    $this->withHeaders(encabezadosApi($this->cajero, $this->empresa) + ['Idempotency-Key' => 'pago-g-1'])->postJson("/api/v1/gastos/{$uuid}/pagar")
        ->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.uuid', $pago->json('data.uuid'));
    expect(MovimientoCaja::query()->where('origen_uuid', $uuid)->count())->toBe(1);

    $hg = encabezadosApi($this->gerente, $this->empresa);
    $this->withHeaders($hg + ['Idempotency-Key' => 'rev-1'])->postJson("/api/v1/gastos/{$uuid}/reversar", ['motivo' => 'Error de captura'])
        ->assertOk()->assertJsonPath('data.estado', 'reversado');

    $hist = $this->withHeaders(encabezadosApi($this->ejecutivo, $this->empresa))->getJson("/api/v1/gastos/{$uuid}/historial")->assertOk();
    expect(collect($hist->json('data.historial'))->pluck('estado_nuevo')->all())->toBe(['borrador', 'solicitado', 'autorizado', 'pagado', 'reversado']);
});

it('rechaza montos numéricos (float JSON) y totales con más de 2 decimales', function () {
    $h = encabezadosApi($this->ejecutivo, $this->empresa);
    $this->withHeaders($h)->postJson('/api/v1/gastos', ($this->cuerpo)(['subtotal' => 500.5]))->assertStatus(422);
    $this->withHeaders($h)->postJson('/api/v1/gastos', ($this->cuerpo)(['subtotal' => '500.555']))->assertStatus(422);
    expect(Gasto::query()->count())->toBe(0);
});

it('niega acciones sin permiso o fuera del ámbito', function () {
    $g = E::gasto($this->ejecutivo, $this->sucursal, '100.00');

    // Sin permiso de autorizar.
    $this->withHeaders(encabezadosApi($this->ejecutivo, $this->empresa))->postJson("/api/v1/gastos/{$g->uuid}/autorizar")->assertForbidden();
    // Sin permiso de reportes ni de exportación.
    $this->withHeaders(encabezadosApi($this->ejecutivo, $this->empresa))->getJson('/api/v1/gastos/reportes/resumen?desde=2026-12-01&hasta=2026-12-31')->assertForbidden();
    $this->withHeaders(encabezadosApi($this->ejecutivo, $this->empresa))->getJson('/api/v1/gastos/reportes/exportacion-lendus?desde=2026-12-01&hasta=2026-12-31')->assertForbidden();
    // Catálogo: crear categoría exige permiso a nivel empresa.
    $this->withHeaders(encabezadosApi($this->gerente, $this->empresa))->postJson('/api/v1/gastos/categorias', ['clave' => 'nueva', 'nombre' => 'Nueva'])->assertForbidden();
    // Otra sucursal: no crea en mi sucursal, no ve mi gasto y el listado no lo incluye.
    $ha = encabezadosApi($this->ajeno, $this->empresa);
    $this->withHeaders($ha)->postJson('/api/v1/gastos', ($this->cuerpo)())->assertForbidden();
    $this->withHeaders(encabezadosApi($this->ajeno, $this->empresa))->getJson("/api/v1/gastos/{$g->uuid}")->assertForbidden();
    $lista = $this->withHeaders(encabezadosApi($this->ajeno, $this->empresa))->getJson('/api/v1/gastos')->assertOk();
    expect($lista->json('data'))->toBe([]);
    // Sin token.
    olvidarAutenticacion();
    $this->flushHeaders();
    $this->getJson('/api/v1/gastos')->assertUnauthorized();
});

it('aísla por empresa en la API: un gasto de otra empresa responde 404', function () {
    $g = E::gasto($this->ejecutivo, $this->sucursal, '100.00');
    $otra = E::empresa();
    $intruso = usuarioConPermisos($otra, [Permisos::GASTO_VER]);

    $this->withHeaders(encabezadosApi($intruso, $otra))->getJson("/api/v1/gastos/{$g->uuid}")->assertNotFound();
    $this->withHeaders(encabezadosApi($intruso, $otra))->getJson('/api/v1/gastos')->assertOk()->assertJsonPath('data', []);
});

it('expone categorías y clasificaciones, y resume reportes para quien tiene permiso', function () {
    $director = usuarioConPermisos($this->empresa, [Permisos::CATEGORIA_VER, Permisos::CLASIFICACION_VER, Permisos::REPORTE_VER, Permisos::GASTO_EXPORTAR]);
    $h = encabezadosApi($director, $this->empresa);

    $cats = $this->withHeaders($h)->getJson('/api/v1/gastos/categorias')->assertOk();
    expect(collect($cats->json('data'))->pluck('clave'))->toContain('combustible', 'renta_local');
    $this->withHeaders(encabezadosApi($director, $this->empresa))->getJson('/api/v1/gastos/clasificaciones')->assertOk()->assertJsonCount(15, 'data');
    $this->withHeaders(encabezadosApi($director, $this->empresa))->getJson('/api/v1/gastos/reportes/resumen?desde=2026-12-01&hasta=2026-12-31')
        ->assertOk()->assertJsonPath('data.kpi.opex', '0.00');
    $this->withHeaders(encabezadosApi($director, $this->empresa))->getJson('/api/v1/gastos/reportes/exportacion-lendus?desde=2026-12-01&hasta=2026-12-31')
        ->assertOk()->assertJsonPath('data.hoja', 'Gastos')->assertJsonPath('data.encabezados.0', 'Empleado');
});

it('captura atribución y prorrateo por API y los devuelve en el recurso', function () {
    $g2 = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER], $this->sucursal);
    $h = encabezadosApi($this->ejecutivo, $this->empresa);

    $this->withHeaders($h)->postJson('/api/v1/gastos', ($this->cuerpo)(['alcance_atribucion' => null]))
        ->assertStatus(422)->assertJsonPath('error.codigo', 'gastos.atribucion_requerida');

    $r = $this->withHeaders($h)->postJson('/api/v1/gastos', ($this->cuerpo)([
        'alcance_atribucion' => 'individual',
        'prorrateo' => [
            ['destino_tipo' => 'usuario', 'destino' => $this->cajero->uuid, 'porcentaje' => '75'],
            ['destino_tipo' => 'usuario', 'destino' => $g2->uuid, 'porcentaje' => '25'],
        ],
    ]))->assertCreated()
        ->assertJsonPath('data.prorrateado', true)
        ->assertJsonPath('data.prorrateo.0.monto', '435.00')   // 580.00 × 75 %
        ->assertJsonPath('data.prorrateo.1.monto', '145.00')
        ->assertJsonPath('data.prorrateo.1.destino.uuid', $g2->uuid);

    // PATCH sin prorrateo conserva el existente.
    $this->withHeaders(encabezadosApi($this->ejecutivo, $this->empresa))->patchJson('/api/v1/gastos/'.$r->json('data.uuid'), ['concepto' => 'Gasolina ruta sur'])
        ->assertOk()->assertJsonPath('data.prorrateo.0.porcentaje', '75.000000');
});
