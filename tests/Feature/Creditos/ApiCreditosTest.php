<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

it('lista, detalla y muestra calendario, movimientos, estado de cuenta y cotización con montos como cadena', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);
    pagar($credito, '888.49', '2026-02-15');

    $this->getJson('/api/v1/creditos?numero_contrato='.$credito->numero_contrato)->assertOk()
        ->assertJsonPath('data.0.uuid', $credito->uuid)
        ->assertJsonPath('data.0.saldo.saldo_capital', '9211.51')
        ->assertJsonMissingPath('data.0.id');
    $this->getJson('/api/v1/creditos?numero_contrato=ORI26*')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/creditos?numero_contrato=XXX26M9999')->assertOk()->assertJsonCount(0, 'data');

    $this->getJson("/api/v1/creditos/{$credito->uuid}")->assertOk()->assertJsonPath('data.monto', '10000.00')->assertJsonPath('data.estado', 'vigente');
    $this->getJson("/api/v1/creditos/{$credito->uuid}/calendario")->assertOk()->assertJsonCount(12, 'data.cuotas')
        ->assertJsonPath('data.cuotas.0.estado', 'pagada')->assertJsonPath('data.cuotas.1.monto_programado', '888.49');
    $this->getJson("/api/v1/creditos/{$credito->uuid}/movimientos")->assertOk()->assertJsonPath('data.0.tipo', 'pago')->assertJsonPath('data.0.monto', '888.49');
    $this->getJson("/api/v1/creditos/{$credito->uuid}/estado-cuenta")->assertOk()->assertJsonPath('data.pagos.0.monto', '888.49');
    // 2026-03-01: 9,211.51 + 92.12 × 14/28 = 9,257.57
    $this->getJson("/api/v1/creditos/{$credito->uuid}/cotizacion-liquidacion?fecha=2026-03-01")->assertOk()->assertJsonPath('data.total', '9257.57');
});

it('niega cada acción sin su permiso', function () {
    $c = prepararCreditos($this, [], ['creditos.credito.ver', 'creditos.calendario.ver', 'creditos.liquidacion.cotizar', 'creditos.cargo.registrar', 'creditos.traspaso.ver']);
    $credito = creditoActivo($c);
    $this->getJson('/api/v1/creditos')->assertForbidden();
    $this->getJson("/api/v1/creditos/{$credito->uuid}")->assertForbidden();
    $this->getJson("/api/v1/creditos/{$credito->uuid}/calendario")->assertForbidden();
    $this->getJson("/api/v1/creditos/{$credito->uuid}/cotizacion-liquidacion")->assertForbidden();
    $this->postJson("/api/v1/creditos/{$credito->uuid}/cargos", ['monto' => '10.00', 'codigo' => 'gastos'], claveIdem())->assertForbidden();
    $this->getJson('/api/v1/creditos/traspasos')->assertForbidden();
});

it('rechaza montos numéricos (float) y exige Idempotency-Key en cargos', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);
    $this->postJson("/api/v1/creditos/{$credito->uuid}/cargos", ['monto' => 10.5, 'codigo' => 'gastos_cobranza'], claveIdem())->assertUnprocessable();
    $this->postJson("/api/v1/creditos/{$credito->uuid}/cargos", ['monto' => '10.50', 'codigo' => 'gastos_cobranza'])->assertStatus(428);
    $clave = claveIdem();
    $a = $this->postJson("/api/v1/creditos/{$credito->uuid}/cargos", ['monto' => '10.50', 'codigo' => 'gastos_cobranza', 'fecha_valor' => '2026-02-01'], $clave)->assertCreated();
    $this->postJson("/api/v1/creditos/{$credito->uuid}/cargos", ['monto' => '10.50', 'codigo' => 'gastos_cobranza', 'fecha_valor' => '2026-02-01'], $clave)->assertOk()
        ->assertJsonPath('data.movimiento_uuid', $a->json('data.movimiento_uuid'));
});

it('aísla los créditos por empresa', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);
    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    Sanctum::actingAs(usuarioOriginacion($otra));
    $this->getJson("/api/v1/creditos/{$credito->uuid}")->assertNotFound()->assertJsonPath('error.codigo', 'creditos.no_encontrado');
    $this->getJson('/api/v1/creditos')->assertOk()->assertJsonCount(0, 'data');
});

it('la app cliente solo ve sus propios créditos y la cuenta de depósito sin caché', function () {
    $c = prepararCreditos($this);
    $propio = creditoActivo($c);
    $ajeno = creditoActivo($c);
    $cliente = User::factory()->create(['tipo_usuario' => 'cliente', 'persona_id' => $propio->persona_id, 'empresa_id' => $c['empresa']->id]);
    Sanctum::actingAs($cliente);

    $this->getJson('/api/v1/creditos/mis-creditos')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $propio->uuid)
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson("/api/v1/creditos/mis-creditos/{$ajeno->uuid}")->assertNotFound();
    $this->getJson("/api/v1/creditos/mis-creditos/{$propio->uuid}/calendario")->assertOk()->assertJsonCount(12, 'data');
    $this->getJson("/api/v1/creditos/mis-creditos/{$propio->uuid}/saldo")->assertOk()->assertJsonPath('data.saldo_capital', '10000.00');
    $r = $this->getJson("/api/v1/creditos/mis-creditos/{$propio->uuid}/cuenta-deposito")->assertOk()->assertJsonPath('data.credito_uuid', $propio->uuid);
    expect($r->json('data.referencia_pago'))->toBeString()->not->toBe('');

    // Un usuario interno no usa los endpoints de cliente; un cliente no usa los internos de cartera.
    Sanctum::actingAs($c['usuario']);
    $this->getJson('/api/v1/creditos/mis-creditos')->assertForbidden();
});
