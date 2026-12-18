<?php

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\ReimpresionComprobanteCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\GeneradorPdfFalso;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->cajero = User::factory()->create();
    $this->supervisor = User::factory()->create();
    $this->caja = E::caja(['fondo_fijo' => '1000.00']);
    $this->como = function (User $usuario) {
        app('auth')->forgetGuards();
        Sanctum::actingAs($usuario, ['*']);

        return $this;
    };
    ($this->como)($this->cajero);
});

/** Token Sanctum del supervisor ligado a la empresa (lo que la app obtiene al autenticarlo). */
function cajaTokenSupervisor(User $supervisor, Empresa $empresa): string
{
    $nuevo = $supervisor->createToken('supervisor-caja');
    $nuevo->accessToken->forceFill(['empresa_id' => $empresa->id])->save();

    return $nuevo->plainTextToken;
}

function cajaConteoJson(string $monto): array
{
    return array_map(fn (array $r) => ['tipo' => $r['tipo']->value, 'valor' => (string) $r['valor'], 'cantidad' => $r['cantidad']], E::conteoDe($monto)->renglones);
}

it('administra cajas sin exponer ids internos y valida la cuenta contable', function () {
    $sucursal = Sucursal::factory()->create();
    $cuerpo = ['codigo' => 'CAJA-01', 'nombre' => 'Caja principal', 'tipo' => 'principal', 'sucursal_uuid' => $sucursal->uuid,
        'limite_efectivo' => '50000.00', 'fondo_fijo' => '2000.00', 'tolerancia_diferencia' => '10.00', 'permite_desembolsos' => true];

    $uuid = $this->postJson('/api/v1/caja/cajas', $cuerpo)->assertCreated()
        ->assertJsonPath('data.codigo', 'CAJA-01')->assertJsonPath('data.limite_efectivo', '50000.00')
        ->assertJsonPath('data.sucursal_uuid', $sucursal->uuid)->assertJsonMissingPath('data.id')->json('data.uuid');

    $this->postJson('/api/v1/caja/cajas', $cuerpo)->assertStatus(409);
    $this->postJson('/api/v1/caja/cajas', ['cuenta_contable_efectivo' => '1.1'] + array_merge($cuerpo, ['codigo' => 'CAJA-02']))->assertStatus(422);
    $this->postJson('/api/v1/caja/cajas', array_merge($cuerpo, ['codigo' => 'CAJA-03', 'fondo_fijo' => 100.5]))->assertStatus(422);

    $this->patchJson("/api/v1/caja/cajas/{$uuid}", ['nombre' => 'Caja matriz', 'una_sesion_por_usuario' => false])
        ->assertOk()->assertJsonPath('data.nombre', 'Caja matriz')->assertJsonPath('data.una_sesion_por_usuario', false);
    $this->postJson("/api/v1/caja/cajas/{$uuid}/estado", ['estado' => 'suspendida', 'motivo' => 'Remodelación'])->assertOk()->assertJsonPath('data.estado', 'suspendida');
    $this->getJson("/api/v1/caja/cajas/{$uuid}")->assertOk()->assertJsonPath('data.estado', 'suspendida');
    $this->getJson('/api/v1/caja/cajas')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/caja/denominaciones?moneda=MXN')->assertOk()->assertJsonPath('data.0.valor', '1000.00');

    expect($this->autorizador->permisosVerificados())->toContain(Permisos::CAJA_CREAR, Permisos::CAJA_EDITAR, Permisos::CAJA_CAMBIAR_ESTADO, Permisos::CAJA_VER, Permisos::DENOMINACION_VER);
});

it('abre la sesión con Idempotency-Key: el doble envío crea una sola sesión', function () {
    E::asignar($this->caja, $this->cajero);
    $url = "/api/v1/caja/cajas/{$this->caja->uuid}/sesiones";
    $cuerpo = ['conteo' => cajaConteoJson('1000.00')];

    $this->postJson($url, $cuerpo)->assertStatus(428);
    $primera = $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'abrir-1'])->assertCreated()
        ->assertJsonPath('data.estado', 'abierta')->assertJsonPath('data.saldos.efectivo_esperado', '1000.00');
    $segunda = $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'abrir-1'])->assertOk();

    expect($segunda->json('data.uuid'))->toBe($primera->json('data.uuid'))
        ->and(SesionCaja::query()->count())->toBe(1);

    $this->postJson($url, ['conteo' => cajaConteoJson('900.00')], ['Idempotency-Key' => 'abrir-1'])->assertStatus(409); // misma clave, contenido distinto
    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'abrir-2'])->assertStatus(409)->assertJsonPath('error.codigo', 'caja.sesion_ya_abierta');
});

it('registra ingresos y egresos de forma idempotente, rechaza floats y exige supervisor en egresos', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    $ingreso = ['monto' => '250.00', 'concepto' => 'Recuperación de gastos', 'cuenta_contrapartida' => '4.3.02'];

    $a = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/ingresos", $ingreso, ['Idempotency-Key' => 'ing-1'])->assertCreated();
    $b = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/ingresos", $ingreso, ['Idempotency-Key' => 'ing-1'])->assertOk();
    expect($b->json('data.uuid'))->toBe($a->json('data.uuid'))
        ->and(MovimientoCaja::query()->where('tipo', 'ingreso_otro')->count())->toBe(1);

    $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/ingresos", ['monto' => 250.5] + $ingreso, ['Idempotency-Key' => 'ing-2'])
        ->assertStatus(422);
    $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/ingresos", ['monto' => '0.00'] + $ingreso, ['Idempotency-Key' => 'ing-3'])
        ->assertStatus(422);

    $egreso = ['tipo' => 'egreso_autorizado', 'monto' => '120.00', 'concepto' => 'Compra de garrafones', 'cuenta_contrapartida' => '5.3.01'];
    $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/egresos", $egreso, ['Idempotency-Key' => 'egr-1'])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'caja.autorizacion_requerida');
    $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/egresos", $egreso, ['Idempotency-Key' => 'egr-2', 'X-Autorizacion-Supervisor' => 'token-falso'])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'caja.supervisor_invalido');
    $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/egresos", $egreso, ['Idempotency-Key' => 'egr-3', 'X-Autorizacion-Supervisor' => cajaTokenSupervisor($this->cajero, $this->empresa)])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'caja.segregacion');
    $mov = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/egresos", $egreso, ['Idempotency-Key' => 'egr-4', 'X-Autorizacion-Supervisor' => cajaTokenSupervisor($this->supervisor, $this->empresa)])
        ->assertCreated()->assertJsonPath('data.autorizado_por_uuid', $this->supervisor->uuid);

    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}")->assertOk()
        ->assertJsonPath('data.saldos.efectivo_esperado', '1130.00')
        ->assertJsonPath('data.saldos.por_medio.efectivo.salidas', '120.00');

    $this->postJson("/api/v1/caja/movimientos/{$mov->json('data.uuid')}/reversar", ['motivo' => 'Compra cancelada'], ['Idempotency-Key' => 'rev-1', 'X-Autorizacion-Supervisor' => cajaTokenSupervisor($this->supervisor, $this->empresa)])
        ->assertCreated()->assertJsonPath('data.tipo', 'reverso')->assertJsonPath('data.revierte_uuid', $mov->json('data.uuid'));
    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}/movimientos")->assertOk()->assertJsonCount(4, 'data');
});

it('niega cada acción sin su permiso', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    $casos = [
        [Permisos::SESION_ABRIR, 'post', "/api/v1/caja/cajas/{$this->caja->uuid}/sesiones", ['conteo' => []]],
        [Permisos::SESION_VER, 'get', "/api/v1/caja/sesiones/{$sesion->uuid}", []],
        [Permisos::INGRESO_REGISTRAR, 'post', "/api/v1/caja/sesiones/{$sesion->uuid}/ingresos", ['monto' => '1.00', 'concepto' => 'abc', 'cuenta_contrapartida' => '4.3.02']],
        [Permisos::SESION_CERRAR, 'post', "/api/v1/caja/sesiones/{$sesion->uuid}/cerrar", ['conteo' => []]],
        [Permisos::ARQUEO_REGISTRAR, 'post', "/api/v1/caja/sesiones/{$sesion->uuid}/arqueos", ['conteo' => []]],
        [Permisos::TRANSFERENCIA_ENVIAR, 'post', "/api/v1/caja/sesiones/{$sesion->uuid}/transferencias", ['caja_destino_uuid' => $this->caja->uuid, 'monto' => '1.00']],
        [Permisos::CAJA_VER, 'get', "/api/v1/caja/cajas/{$this->caja->uuid}", []],
        [Permisos::HISTORIAL_VER, 'get', '/api/v1/caja/sesiones', []],
        [Permisos::DIFERENCIA_VER, 'get', '/api/v1/caja/diferencias', []],
    ];

    foreach ($casos as [$permiso, $metodo, $url, $cuerpo]) {
        $this->autorizador->permisosDenegados = [$permiso];
        $this->json(strtoupper($metodo), $url, $cuerpo, ['Idempotency-Key' => 'k-'.$permiso])->assertForbidden();
    }

    expect(MovimientoCaja::query()->where('sesion_id', $sesion->id)->count())->toBe(1);
});

it('sin ver_otras un usuario solo consulta sus sesiones', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    $otro = User::factory()->create();
    ($this->como)($otro);

    $this->autorizador->denegadosPorUsuario[$otro->id] = [Permisos::SESION_VER_OTRAS];
    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}")->assertForbidden();
    $this->getJson('/api/v1/caja/sesiones')->assertOk()->assertJsonCount(0, 'data');

    $this->autorizador->denegadosPorUsuario = [];
    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}")->assertOk();
    $this->getJson('/api/v1/caja/sesiones')->assertOk()->assertJsonCount(1, 'data');
});

it('aísla empresas: cajas y sesiones de otra empresa responden 404', function () {
    $otra = Empresa::factory()->create();
    $ajena = enEmpresa($otra, fn () => Caja::factory()->create());

    $this->getJson("/api/v1/caja/cajas/{$ajena->uuid}")->assertNotFound();
    $this->postJson("/api/v1/caja/cajas/{$ajena->uuid}/sesiones", ['conteo' => []], ['Idempotency-Key' => 'x'])->assertNotFound();
    $this->getJson('/api/v1/caja/cajas')->assertOk()->assertJsonCount(1, 'data');
});

it('cierra por API, entrega comprobantes, PDF y bitácora de reimpresiones', function () {
    $pdf = new GeneradorPdfFalso;
    app()->instance(GeneradorPdf::class, $pdf);
    $sesion = E::abrir($this->caja, $this->cajero, '1000.00');

    [, $coordinadora] = E::boveda();
    $url = "/api/v1/caja/sesiones/{$sesion->uuid}/cerrar";

    // Sin coordinadora no se cierra con efectivo.
    $this->postJson($url, ['conteo' => cajaConteoJson('1000.00')], ['Idempotency-Key' => 'cierre-0'])
        ->assertStatus(422)->assertJsonPath('error.codigo', 'caja.entrega_requerida');

    $cuerpo = ['conteo' => cajaConteoJson('1000.00'), 'coordinadora_uuid' => $coordinadora->uuid];
    $cierre = $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'cierre-1'])
        ->assertCreated()->assertJsonPath('data.estado', 'pendiente_entrega')->assertJsonPath('data.corte.diferencia', '0.00')
        ->assertJsonPath('data.entrega.estado', 'pendiente_recepcion')->assertJsonPath('data.entrega.monto', '1000.00');
    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'cierre-1'])
        ->assertOk()->assertJsonPath('data.corte.uuid', $cierre->json('data.corte.uuid'));
    $this->postJson($url, $cuerpo, ['Idempotency-Key' => 'cierre-2'])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'caja.sesion_ya_cerrada');

    // La coordinadora ve su bandeja y recibe con su conteo (idempotente).
    $entrega = $cierre->json('data.entrega.uuid');
    ($this->como)($coordinadora);
    $this->getJson('/api/v1/caja/entregas')->assertOk()->assertJsonPath('data.0.uuid', $entrega);
    $this->postJson("/api/v1/caja/entregas/{$entrega}/recibir", ['conteo' => cajaConteoJson('1000.00')], ['Idempotency-Key' => 'rec-1'])
        ->assertOk()->assertJsonPath('data.estado', 'recibida');
    $this->postJson("/api/v1/caja/entregas/{$entrega}/recibir", ['conteo' => cajaConteoJson('1000.00')], ['Idempotency-Key' => 'rec-1'])->assertOk();
    $this->get("/api/v1/caja/entregas/{$entrega}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->ultimaLlamada()['html'])->toContain('Entregó')->toContain('Recibió (coordinadora)')->toContain('1000.00');
    $this->get('/api/v1/caja/entregas/exportar?desde=2000-01-01&hasta=2100-01-01')->assertOk();
    ($this->como)($this->cajero);
    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}")->assertOk()->assertJsonPath('data.estado', 'cerrada')->assertJsonPath('data.efectivo_final_cierre', '0.00');

    $comprobantes = $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}/comprobantes")->assertOk()->json('data');
    expect(collect($comprobantes)->pluck('tipo')->all())->toBe(['apertura', 'cierre', 'entrega_efectivo', 'recepcion_entrega']);
    $uuid = $comprobantes[1]['uuid'];

    $this->get("/api/v1/caja/comprobantes/{$uuid}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->postJson("/api/v1/caja/comprobantes/{$uuid}/reimprimir", ['motivo' => 'Cliente lo extravió'])
        ->assertOk()->assertJsonPath('data.reimpresion', 1)->assertJsonPath('data.leyenda', 'REIMPRESIÓN 1');
    $this->post("/api/v1/caja/comprobantes/{$uuid}/reimprimir", ['motivo' => 'Copia para auditoría', 'formato' => 'pdf'])
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $ultima = $pdf->ultimaLlamada();
    expect($ultima['vista'])->toBe('pdf.caja.comprobante')
        ->and($ultima['html'])->toContain('REIMPRESIÓN 2')
        ->and($ultima['html'])->toContain('1000.00')
        ->and(ReimpresionComprobanteCaja::query()->where('comprobante_id', ComprobanteCaja::query()->where('uuid', $uuid)->value('id'))->pluck('numero')->all())->toBe([1, 2]);

    $this->getJson("/api/v1/caja/comprobantes/{$uuid}")->assertOk()->assertJsonPath('data.reimpresiones', 2)->assertJsonPath('data.datos.efectivo_contado', '1000.00');
});

it('transfiere entre cajas y gestiona diferencias por API con segregación', function () {
    $destino = E::caja();
    $receptor = User::factory()->create();
    $sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    $sesionDestino = E::abrir($destino, $receptor);

    $t = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/transferencias", ['caja_destino_uuid' => $destino->uuid, 'monto' => '400.00'], ['Idempotency-Key' => 'tr-1'])
        ->assertCreated()->assertJsonPath('data.estado', 'enviada')->json('data.uuid');
    $this->getJson("/api/v1/caja/transferencias?caja_uuid={$destino->uuid}&estado=enviada")->assertOk()->assertJsonCount(1, 'data');

    ($this->como)($receptor);
    $this->postJson("/api/v1/caja/transferencias/{$t}/recibir", [], ['Idempotency-Key' => 'rc-1'])->assertOk()->assertJsonPath('data.estado', 'recibida');
    $this->getJson("/api/v1/caja/sesiones/{$sesionDestino->uuid}")->assertOk()->assertJsonPath('data.saldos.efectivo_esperado', '400.00');

    // Arqueo con faltante → diferencia → justificación → autorización por supervisor.
    ($this->como)($this->cajero);
    $arqueo = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/arqueos", ['conteo' => cajaConteoJson('590.00')], ['Idempotency-Key' => 'aq-1'])
        ->assertCreated()->assertJsonPath('data.diferencia', '-10.00')->json('data.uuid');
    $dif = $this->postJson("/api/v1/caja/sesiones/{$sesion->uuid}/diferencias", ['arqueo_uuid' => $arqueo], ['Idempotency-Key' => 'df-1'])
        ->assertCreated()->assertJsonPath('data.tipo', 'faltante')->json('data.uuid');
    $this->postJson("/api/v1/caja/diferencias/{$dif}/justificar", ['justificacion' => 'Billete falso detectado en arqueo.'])->assertOk()->assertJsonPath('data.estado', 'justificada');
    $this->postJson("/api/v1/caja/diferencias/{$dif}/autorizar", [], ['Idempotency-Key' => 'au-1'])->assertForbidden()->assertJsonPath('error.codigo', 'caja.segregacion');

    ($this->como)($this->supervisor);
    $this->postJson("/api/v1/caja/diferencias/{$dif}/autorizar", ['comentario' => 'Procede'], ['Idempotency-Key' => 'au-2'])
        ->assertOk()->assertJsonPath('data.estado', 'contabilizada');
    expect($this->autorizador->permisosVerificados())->toContain(Permisos::DIFERENCIA_AUTORIZAR);

    $this->getJson('/api/v1/caja/diferencias?estado=contabilizada')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.poliza_uuid', fn ($v) => is_string($v));
});

it('la bandeja de entregas pagina por cursor (keyset) sin repetir ni omitir entregas', function () {
    [, $coordinadora] = E::boveda();
    $uuids = [];
    foreach (range(1, 3) as $i) {
        $caja = E::caja(['fondo_fijo' => '0.00', 'conserva_fondo_fijo' => false]);
        $cajero = User::factory()->create();
        $sesion = E::abrir($caja, $cajero);
        E::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoPago, '100.00');
        E::cerrar($sesion, $cajero, '100.00', null, $coordinadora, false);
        $uuids[] = E::entregaPendiente($sesion)->uuid;
    }

    ($this->como)($coordinadora);
    $p1 = $this->getJson('/api/v1/caja/entregas?por_pagina=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonMissingPath('meta.total');
    $cursor = $p1->json('siguiente');
    expect($cursor)->toBeString();
    $p2 = $this->getJson('/api/v1/caja/entregas?por_pagina=2&cursor='.urlencode($cursor))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('siguiente', null);

    // Orden descendente por id: la más reciente primero.
    expect([...array_column($p1->json('data'), 'uuid'), ...array_column($p2->json('data'), 'uuid')])->toBe(array_reverse($uuids));
});
