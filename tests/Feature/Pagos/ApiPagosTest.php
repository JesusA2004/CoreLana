<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Datos\DatosPagoCampo;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    cajaAbiertaPagos($this->c);
});

it('POST /pagos/caja: exige Idempotency-Key, rechaza números JSON y repite la misma respuesta con la misma llave', function () {
    $cuerpo = ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49'];
    $this->postJson('/api/v1/pagos/caja', $cuerpo)->assertStatus(428);
    $this->postJson('/api/v1/pagos/caja', ['credito_uuid' => $this->credito->uuid, 'monto' => 888.49], claveIdem())->assertStatus(422)->assertJsonValidationErrors('monto');

    $llave = claveIdem();
    $r1 = $this->postJson('/api/v1/pagos/caja', $cuerpo, $llave)->assertCreated()
        ->assertJsonPath('data.estado', 'aplicado')->assertJsonPath('data.monto_aplicado', '888.49')->assertJsonPath('data.recibo.folio', fn ($f) => is_string($f));
    $r2 = $this->postJson('/api/v1/pagos/caja', $cuerpo, $llave)->assertOk();
    expect($r2->json('data.uuid'))->toBe($r1->json('data.uuid'))->and(Pago::query()->count())->toBe(1);
    expect($r1->json('data'))->not->toHaveKey('id');

    $this->getJson('/api/v1/pagos/'.$r1->json('data.uuid'))->assertOk()
        ->assertJsonPath('data.aplicaciones.0.categoria', 'interes_ordinario')->assertJsonPath('data.aplicaciones.0.monto', '100.00');
});

it('POST /pagos/campo: el mismo origen offline con otra llave devuelve el pago existente marcado como repetido', function () {
    $origen = (string) Str::uuid7();
    $cuerpo = ['origen_offline_uuid' => $origen, 'credito_uuid' => $this->credito->uuid, 'monto' => '300.00', 'fecha_valor' => '2026-02-15'];
    $a = $this->postJson('/api/v1/pagos/campo', $cuerpo, claveIdem())->assertCreated();
    $b = $this->postJson('/api/v1/pagos/campo', $cuerpo, claveIdem())->assertCreated();
    expect($b->json('data.uuid'))->toBe($a->json('data.uuid'))->and($b->json('data.repetido'))->toBeTrue()->and(Pago::query()->count())->toBe(1);
});

it('sin permiso responde 403 y no persiste', function () {
    $this->c['autorizador']->denegados = [Permisos::PAGO_REGISTRAR_CAJA];
    $this->postJson('/api/v1/pagos/caja', ['credito_uuid' => $this->credito->uuid, 'monto' => '10.00'], claveIdem())->assertForbidden();
    expect(Pago::query()->count())->toBe(0);
});

it('POST /pagos/simular devuelve la prelación exacta sin persistir nada', function () {
    $movimientos = DB::table('movimientos_credito')->count();
    $r = $this->postJson('/api/v1/pagos/simular', ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49'])->assertOk();
    expect($r->json('data.simulacion'))->toBeTrue()
        ->and($r->json('data.desglose'))->toBe([['concepto' => 'Capital', 'monto' => '788.49'], ['concepto' => 'Interés ordinario', 'monto' => '100.00']])
        ->and($r->json('data.saldo.antes'))->toBe('10661.86')
        ->and($r->json('data.saldo.despues'))->toBe('9773.37') // 10,661.86 − 888.49
        ->and(DB::table('movimientos_credito')->count())->toBe($movimientos)
        ->and(Pago::query()->count())->toBe(0);
});

it('GET /pagos/{uuid}/comprobante entrega el contrato de datos del ticket', function () {
    $uuid = $this->postJson('/api/v1/pagos/caja', ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49'], claveIdem())->json('data.uuid');
    $r = $this->getJson("/api/v1/pagos/{$uuid}/comprobante")->assertOk();
    expect($r->json('data'))->toHaveKeys(['empresa.nombre', 'sucursal.nombre', 'gestor.nombre', 'cliente.nombre_corto', 'credito.numero_contrato',
        'pago.monto', 'pago.excedente', 'saldo.antes', 'saldo.despues', 'saldo.provisional', 'proximo_pago.fecha', 'proximo_pago.monto', 'folio',
        'fecha_hora', 'reimpresion.numero', 'referencia_pago', 'cuenta_deposito.banco', 'cuenta_deposito.clabe_enmascarada', 'qr.url_validacion', 'desglose'])
        ->and($r->json('data.saldo.provisional'))->toBeFalse()
        ->and($r->json('data.proximo_pago'))->toBe(['fecha' => '2026-03-15', 'monto' => '888.49']);
});

it('aislamiento por empresa: un pago de otra empresa no existe para esta', function () {
    $otra = Empresa::factory()->create();
    $contexto = app(ContextoEmpresa::class);
    $ajeno = $contexto->ejecutarEn($otra->id, fn () => app(ServicioPagos::class)->registrarPagoCampo(new DatosPagoCampo(
        monto: '50.00', fechaValor: '2026-02-15', operador: $this->c['usuario'], origenOfflineUuid: (string) Str::uuid7(), numeroContrato: 'X-1',
    ))->pago);
    $this->getJson('/api/v1/pagos/'.$ajeno->uuid)->assertNotFound();
    $this->getJson('/api/v1/pagos/'.$ajeno->uuid.'/comprobante')->assertNotFound();
    expect(Pago::query()->count())->toBe(0);
});

it('app del cliente: ve solo sus pagos y recibos; el QR firmado valida el recibo sin sesión', function () {
    $uuid = $this->postJson('/api/v1/pagos/caja', ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49'], claveIdem())->json('data.uuid');
    $recibo = Recibo::query()->sole();

    $cliente = User::factory()->create(['tipo_usuario' => 'cliente', 'persona_id' => $this->credito->persona_id, 'empresa_id' => $this->c['empresa']->id]);
    $otroCliente = User::factory()->create(['tipo_usuario' => 'cliente', 'persona_id' => clienteOriginacion($this->c['sucursal'])->persona_id, 'empresa_id' => $this->c['empresa']->id]);

    Sanctum::actingAs($cliente);
    $this->getJson('/api/v1/pagos/cliente/pagos')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $uuid)
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson("/api/v1/pagos/cliente/recibos/{$recibo->uuid}")->assertOk();
    $this->get("/api/v1/pagos/cliente/recibos/{$recibo->uuid}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    Sanctum::actingAs($otroCliente);
    $this->getJson('/api/v1/pagos/cliente/pagos')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/pagos/cliente/recibos/{$recibo->uuid}")->assertNotFound();
    $this->getJson("/api/v1/pagos/cliente/creditos/{$this->credito->uuid}/historial")->assertNotFound();

    Sanctum::actingAs($this->c['usuario']); // un usuario interno no usa la API del cliente
    $this->getJson('/api/v1/pagos/cliente/pagos')->assertForbidden();

    $url = $recibo->datos['url_validacion'];
    $this->getJson($url)->assertOk()->assertJsonPath('data.folio', $recibo->folio)->assertJsonPath('data.vigente', true)
        ->assertJsonMissingPath('data.cliente');
    $this->getJson(preg_replace('/signature=[^&]+/', 'signature=alterada', $url))->assertForbidden();
});
