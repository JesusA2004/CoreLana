<?php

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Servicios\ServicioEntregasEfectivo;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Modelos\HistorialCasoRevision;
use App\Dominios\Revisiones\Permisos as P;
use App\Dominios\Revisiones\Servicios\IndiceCasosRevision;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja;

require_once __DIR__.'/../Pagos/Soporte/apoyo.php';
require_once __DIR__.'/../Sincronizacion/Soporte/escenario.php';
require_once __DIR__.'/Soporte/apoyo.php';

/*
| Fuentes reales de los dominios dueños (Pagos, Sincronización, Caja) alimentando la bandeja por outbox y
| resolviéndose desde la API de Revisiones.
|
| Cálculo a mano (crédito base de tests/Feature/Pagos/Soporte/apoyo.php): 10,000.00 al 1 % mensual, desembolsado
| 2026-01-15, cuota nivelada 888.49; cuota 1 (2026-02-15) = interés 10,000 × 0.01 = 100.00 + capital 788.49.
| Cobro 888.49 con fecha valor 2026-02-15 ⇒ saldo de capital 10,000.00 − 788.49 = 9,211.51.
*/

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    $this->empresaId = $this->c['empresa']->id;
    $this->gestor = otroUsuarioPagos($this->c);
    usuarioConPermisos($this->c['empresa'], [...sinPermisosGestor(), P::BANDEJA_VER_SUCURSAL, P::CASO_RESOLVER], $this->c['sucursal'], $this->gestor);
    $this->supervisor = usuarioConPermisos($this->c['empresa'], [P::BANDEJA_VER_SUCURSAL, P::CASO_TOMAR, P::CASO_RESOLVER], $this->c['sucursal']);
});

function revSubirOffline($t, array $ops, $gestor, int $empresaId)
{
    olvidarAutenticacion();
    $r = $t->withHeaders(sinEncabezados($gestor, app(ContextoEmpresa::class)->idRequerido() === $empresaId ? Empresa::query()->findOrFail($empresaId) : throw new RuntimeException('contexto')))
        ->postJson('/api/v1/sincronizacion/operaciones', ['lote_uuid' => (string) Str::uuid7(), 'operaciones' => $ops]);
    app(ContextoEmpresa::class)->establecer($empresaId);

    return $r;
}

function revApi($t, $usuario, int $empresaId, ?string $llave = null)
{
    $empresa = Empresa::query()->findOrFail($empresaId);
    $h = encabezadosApi($usuario, $empresa) + ($llave !== null ? ['Idempotency-Key' => $llave] : []);
    app(ContextoEmpresa::class)->establecer($empresaId);

    return $t->flushHeaders()->withHeaders($h);
}

it('pago offline con crédito desconocido: aparece en la bandeja y el supervisor lo resuelve asignando el crédito correcto', function () {
    cajaAbiertaPagos($this->c, $this->gestor);
    $op = sinOp('pago', ['numero_contrato' => 'NO-EXISTE-77', 'monto' => '888.49']);
    revSubirOffline($this, [$op], $this->gestor, $this->empresaId)->assertOk()->assertJsonPath('data.0.estado', 'en_revision');
    $pago = Pago::query()->sole();
    expect($pago->estado)->toBe(EstadoPago::EnRevision)->and($pago->credito_id)->toBeNull();

    revEntregarOutbox();
    revEntregarOutbox(); // re-entrega del relevo: no duplica

    // Un solo caso (el del pago); la operación offline queda cubierta por él.
    expect(CasoRevision::query()->count())->toBe(1);
    $caso = CasoRevision::query()->sole();
    expect($caso->tipo)->toBe('pagos.pago_en_revision')
        ->and($caso->fuente_uuid)->toBe($pago->uuid)
        ->and((string) $caso->monto)->toBe('888.49')
        ->and($caso->sucursal_id)->toBe($this->c['sucursal']->id)
        ->and($caso->generado_por)->toBe($this->gestor->id)
        ->and($caso->motivo)->toBe('credito_no_identificado');

    $lista = revApi($this, $this->supervisor, $this->empresaId)->getJson('/api/v1/revisiones/casos?tipo=pagos.pago_en_revision')->assertOk();
    expect(array_column($lista->json('data'), 'uuid'))->toBe([$caso->uuid]);
    $detalle = revApi($this, $this->supervisor, $this->empresaId)->getJson("/api/v1/revisiones/casos/{$caso->uuid}")->assertOk();
    expect($detalle->json('data.detalle.numero_contrato_capturado'))->toBe('NO-EXISTE-77')
        ->and($detalle->json('data.acciones.0.clave'))->toBe('aplicar')
        ->and($detalle->json('data.acciones.0.campos'))->toBe(['credito_uuid']);

    // Segregación: el gestor que cobró no puede resolver su propio pago aunque tenga el permiso.
    revApi($this, $this->gestor, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'aplicar', 'datos' => ['credito_uuid' => $this->credito->uuid]])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'revisiones.segregacion');

    // Sin crédito, la acción exige credito_uuid.
    revApi($this, $this->supervisor, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'aplicar'])->assertStatus(422);

    $llave = (string) Str::uuid7();
    $cuerpo = ['accion' => 'aplicar', 'datos' => ['credito_uuid' => $this->credito->uuid]];
    $r = revApi($this, $this->supervisor, $this->empresaId, $llave)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", $cuerpo)->assertOk();
    expect($r->json('data.resuelto'))->toBeTrue()
        ->and($r->json('data.estado'))->toBe('resuelto')
        ->and($r->json('data.resultado.estado_fuente'))->toBe('aplicado_con_observacion');
    // Reintento con la misma llave: misma respuesta, sin segundo efecto.
    revApi($this, $this->supervisor, $this->empresaId, $llave)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", $cuerpo)
        ->assertOk()->assertJsonPath('data.resuelto', true);

    $pago->refresh();
    expect($pago->estado)->toBe(EstadoPago::AplicadoConObservacion)
        ->and($pago->credito_id)->toBe($this->credito->id)
        ->and((string) $pago->monto_aplicado)->toBe('888.49')
        ->and(array_column($pago->observaciones, 'codigo'))->toContain('credito_no_identificado', 'resuelto_en_revision')
        ->and((string) AplicacionPago::query()->where('pago_id', $pago->id)->sum('monto'))->toBe('888.49')
        ->and((string) SaldoCredito::query()->where('credito_id', $this->credito->id)->value('saldo_capital'))->toBe('9211.51');

    // La operación offline se reprocesó con el mismo origen ⇒ el mismo pago (el dispositivo ve el resultado).
    $operacion = sinOperacion($op['uuid_cliente']);
    expect($operacion->estado)->toBe('aplicada_con_observacion')
        ->and(json_decode((string) $operacion->referencias, true)['pago_uuid'])->toBe($pago->uuid)
        ->and(Pago::query()->count())->toBe(1);

    $caso->refresh();
    expect($caso->resuelto_por)->toBe($this->supervisor->id)->and($caso->accion_resolucion)->toBe('aplicar')
        ->and(HistorialCasoRevision::query()->where('caso_id', $caso->id)->orderBy('id')->pluck('evento')->all())->toBe(['creado', 'resuelto']);

    // Los eventos posteriores (pago aplicado, reproceso) y la conciliación no reabren ni crean casos.
    revEntregarOutbox();
    app(IndiceCasosRevision::class)->conciliar();
    expect(CasoRevision::query()->count())->toBe(1)->and($caso->fresh()->estado->value)->toBe('resuelto');
});

it('operación offline en revisión (tipo sin manejador): aparece y se resuelve con motivo delegando en Sincronización', function () {
    $op = sinOp('tipo_desconocido_x', ['dato' => 'valor']);
    revSubirOffline($this, [$op], $this->gestor, $this->empresaId)->assertOk()->assertJsonPath('data.0.estado', 'en_revision');
    revEntregarOutbox();

    $caso = CasoRevision::query()->where('tipo', 'sincronizacion.operacion_en_revision')->sole();
    expect($caso->fuente_uuid)->toBe(sinOperacion($op['uuid_cliente'])->uuid)->and($caso->generado_por)->toBe($this->gestor->id);

    revApi($this, $this->supervisor, $this->empresaId)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/tomar")->assertOk();
    revApi($this, $this->supervisor, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'resolver', 'datos' => ['motivo' => 'Captura de prueba del dispositivo, sin efecto']])
        ->assertOk()->assertJsonPath('data.resuelto', true)->assertJsonPath('data.resultado.estado_fuente', 'resuelta');

    $operacion = sinOperacion($op['uuid_cliente']);
    expect($operacion->estado)->toBe('resuelta')
        ->and((int) $operacion->resuelto_por)->toBe($this->supervisor->id)
        ->and($caso->fresh()->estado->value)->toBe('resuelto');

    // El evento sincronizacion.revision_resuelta llega después: no cambia nada.
    revEntregarOutbox();
    expect($caso->fresh()->estado->value)->toBe('resuelto')->and(CasoRevision::query()->count())->toBe(1);
});

it('diferencia de caja en la recepción de la entrega: aparece en la bandeja, se justifica y se autoriza', function () {
    $cajero = $this->gestor;
    $caja = EscenarioCaja::caja(['fondo_fijo' => '0.00'], $this->c['sucursal']);
    $sesion = EscenarioCaja::abrir($caja, $cajero);
    EscenarioCaja::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoPago, '500.00');
    [, $coordinadora] = EscenarioCaja::boveda($this->c['sucursal']);
    EscenarioCaja::cerrar($sesion, $cajero, '500.00', null, $coordinadora, false);
    // La coordinadora cuenta 490.00: faltante de 10.00 contra el cajero.
    app(ServicioEntregasEfectivo::class)->recibir(EscenarioCaja::entregaPendiente($sesion)->uuid, $coordinadora, EscenarioCaja::conteoDe('490.00'));
    $diferencia = DiferenciaCaja::query()->sole();
    expect($diferencia->origen->value)->toBe('entrega')->and((string) $diferencia->monto)->toBe('10.00');

    revEntregarOutbox();
    $caso = CasoRevision::query()->where('tipo', 'caja.diferencia_caja')->sole();
    expect($caso->fuente_uuid)->toBe($diferencia->uuid)
        ->and((string) $caso->monto)->toBe('10.00')
        ->and($caso->generado_por)->toBe($cajero->id)
        ->and($caso->involucrados)->toContain($coordinadora->id)
        ->and($caso->sucursal_id)->toBe($this->c['sucursal']->id);

    $acciones = revApi($this, $this->supervisor, $this->empresaId)->getJson("/api/v1/revisiones/casos/{$caso->uuid}")->assertOk()->json('data.acciones');
    expect(array_column($acciones, 'clave'))->toBe(['justificar']);

    // El cajero (responsable) no puede atender su propia diferencia desde la bandeja.
    revApi($this, $cajero, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'justificar', 'datos' => ['justificacion' => 'Billete faltante en el conteo']])
        ->assertStatus(403);

    revApi($this, $this->supervisor, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'justificar', 'datos' => ['justificacion' => 'Billete de 10 extraviado en el traslado']])
        ->assertOk()->assertJsonPath('data.resuelto', false);
    expect($diferencia->fresh()->estado)->toBe(EstadoDiferenciaCaja::Justificada)
        ->and($caso->fresh()->estado->value)->toBe('abierto')
        ->and($caso->fresh()->referencias['estado'] ?? null)->toBe('registrada'); // se actualiza al conciliar o con el siguiente evento

    revApi($this, $this->supervisor, $this->empresaId, (string) Str::uuid7())
        ->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'autorizar', 'datos' => ['comentario' => 'Se descuenta al cajero']])
        ->assertOk()->assertJsonPath('data.resuelto', true);
    expect($diferencia->fresh()->estado)->toBe(EstadoDiferenciaCaja::Contabilizada)
        ->and($caso->fresh()->estado->value)->toBe('resuelto')
        ->and(DB::table('historial_casos_revision')->where('caso_id', $caso->id)->orderBy('id')->pluck('evento')->all())->toBe(['creado', 'accion_aplicada', 'resuelto']);
});
