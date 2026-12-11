<?php

use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
});

it('consulta la solicitud sin exponer ids internos y con montos como cadena', function () {
    $s = solicitudDesembolso($this->c);
    $json = $this->getJson("/api/v1/desembolsos/solicitudes/{$s->uuid}")->assertOk()->json('data');

    expect($json['uuid'])->toBe($s->uuid)
        ->and($json['neto_a_entregar'])->toBe('9650.00')
        ->and($json['descuentos'][0]['monto'])->toBe('200.00')
        ->and($json)->not->toHaveKey('id')
        ->and(json_encode($json))->not->toContain('"credito_id"');
    $this->getJson('/api/v1/desembolsos/solicitudes?estado=pendiente')->assertOk()->assertJsonCount(1, 'data');
});

it('autoriza y ejecuta en efectivo por API con Idempotency-Key (428 sin ella; repetición = misma respuesta)', function () {
    $s = solicitudDesembolso($this->c);
    Sanctum::actingAs($this->c['autorizador_usuario']);
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/autorizar", ['comentario' => 'OK'])->assertOk()->assertJsonPath('data.estado', 'autorizada');

    Sanctum::actingAs($this->c['cajero']);
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/ejecutar-efectivo", ['caja' => $this->c['caja']->uuid])->assertStatus(428);
    $clave = encabezadoIdem();
    $a = $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/ejecutar-efectivo", ['caja' => $this->c['caja']->uuid], $clave)->assertOk()->json('data');
    $b = $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/ejecutar-efectivo", ['caja' => $this->c['caja']->uuid], $clave)->assertOk()->json('data');

    expect($a['estado'])->toBe('ejecutada')->and($a['monto_neto_entregado'])->toBe('9650.00')->and($b)->toBe($a)
        ->and(Desembolso::query()->count())->toBe(1);
    $this->getJson("/api/v1/desembolsos/{$a['desembolso_uuid']}")->assertOk()->assertJsonPath('data.monto_neto_entregado', '9650.00');
    $this->getJson("/api/v1/desembolsos/{$a['desembolso_uuid']}/comprobante")->assertOk()->assertJsonPath('data.neto_letra', 'NUEVE MIL SEISCIENTOS CINCUENTA PESOS 00/100 M.N.');
    $this->get("/api/v1/desembolsos/{$a['desembolso_uuid']}/comprobante.pdf")->assertOk();
    $this->get("/api/v1/desembolsos/{$a['desembolso_uuid']}/tabla-amortizacion.pdf")->assertOk();
});

it('rechaza montos JSON numéricos (float) y con más de 2 decimales', function () {
    $s = solicitudDesembolso($this->c);
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/descuentos", ['tipo' => 'garantia_liquida', 'monto' => 500.5])->assertUnprocessable();
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/descuentos", ['tipo' => 'garantia_liquida', 'monto' => '500.555'])->assertUnprocessable();
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/descuentos", ['tipo' => 'garantia_liquida', 'monto' => '500.50'])->assertCreated()
        ->assertJsonPath('data.neto_a_entregar', '9149.50');
});

it('cada acción verifica su permiso en el backend', function () {
    $s = autorizada($this->c);
    $this->c['autorizador']->denegados = [Permisos::EJECUTAR_EFECTIVO, Permisos::SOLICITUD_VER, Permisos::SOLICITUD_CANCELAR];
    Sanctum::actingAs($this->c['cajero']);

    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/ejecutar-efectivo", ['caja' => $this->c['caja']->uuid], encabezadoIdem())->assertForbidden();
    $this->getJson("/api/v1/desembolsos/solicitudes/{$s->uuid}")->assertForbidden();
    $this->postJson("/api/v1/desembolsos/solicitudes/{$s->uuid}/cancelar", ['motivo' => 'Prueba de permiso'])->assertForbidden();
    expect(Desembolso::query()->count())->toBe(0)->and($s->fresh()->estado->value)->toBe('autorizada');
});

it('declara un permiso por acción con el formato desembolsos.<recurso>.<accion>', function () {
    $definiciones = Permisos::definiciones();
    $constantes = (new ReflectionClass(Permisos::class))->getConstants();

    expect(array_keys($definiciones))->toEqualCanonicalizing(array_values($constantes));
    foreach (array_keys($definiciones) as $permiso) {
        expect($permiso)->toMatch('/^desembolsos\.[a-z_]+\.[a-z_]+$/');
    }
    expect($definiciones[Permisos::SOLICITUD_AUTORIZAR]['por_monto'])->toBeTrue();
});

it('aísla por empresa: la solicitud de otra empresa no existe en contexto', function () {
    $s = solicitudDesembolso($this->c);
    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);

    expect(SolicitudDesembolso::query()->where('uuid', $s->uuid)->first())->toBeNull()
        ->and(Desembolso::query()->count())->toBe(0);
    $this->getJson("/api/v1/desembolsos/solicitudes/{$s->uuid}")->assertNotFound();

    app(ContextoEmpresa::class)->establecer($this->c['empresa']->id);
    expect(SolicitudDesembolso::query()->where('uuid', $s->uuid)->first())->not->toBeNull();
});
