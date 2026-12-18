<?php

use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja;

require_once __DIR__.'/../Pagos/Soporte/apoyo.php';
require_once __DIR__.'/../Desembolsos/Soporte/apoyo.php';
require_once __DIR__.'/Soporte/escenario.php';

/*
| Integración de los tipos offline `pago` y `desembolso_efectivo` por el endpoint REAL
| POST /api/v1/sincronizacion/operaciones (token de dispositivo).
|
| Cálculos a mano (crédito base de tests/Feature/Pagos/Soporte/apoyo.php): 10,000.00 al 1 % mensual, desembolsado
| 2026-01-15, cuota nivelada 888.49; cuota 1 (2026-02-15) = interés 10,000 × 0.01 = 100.00 + capital 788.49.
|  - Cobro 888.49 el 2026-02-15 ⇒ capital 10,000.00 − 788.49 = 9,211.51.
|  - Liquidación al 2026-02-15 = capital 10,000.00 + interés 100.00 = 10,100.00 ⇒ cobro 10,600.00 deja 500.00 a favor.
| Desembolso (tests/Feature/Desembolsos/Soporte/apoyo.php): 10,000.00 − apertura 200.00 − seguro 150.00 = 9,650.00.
*/

function ppdSubir($t, array $ops, array $h, int $empresaId)
{
    olvidarAutenticacion();
    $r = $t->withHeaders($h)->postJson('/api/v1/sincronizacion/operaciones', ['lote_uuid' => (string) Str::uuid7(), 'operaciones' => $ops]);
    app(ContextoEmpresa::class)->establecer($empresaId);

    return $r;
}

describe('pago offline', function () {
    beforeEach(function () {
        $this->c = prepararPagos($this);
        $this->credito = creditoActivo($this->c, '2026-01-15');
        Carbon::setTestNow('2026-02-15 10:00:00');
        $this->gestor = otroUsuarioPagos($this->c);
        // La API de Sincronización usa el Autorizador real: permisos del protocolo en la sucursal.
        usuarioConPermisos($this->c['empresa'], sinPermisosGestor(), $this->c['sucursal'], $this->gestor);
        $this->h = sinEncabezados($this->gestor, $this->c['empresa']);
        $this->empresaId = $this->c['empresa']->id;
    });

    it('cobro offline: pago aplicado, saldo reducido exacto, movimiento en la caja del gestor, folio ligado; el reenvío no duplica', function () {
        [, $sesion] = cajaAbiertaPagos($this->c, $this->gestor);
        olvidarAutenticacion();
        $bloque = $this->withHeaders($this->h + ['Idempotency-Key' => (string) Str::uuid7()])
            ->postJson('/api/v1/sincronizacion/folios/reservar', ['serie' => 'ticket', 'cantidad' => 10])->assertCreated();
        app(ContextoEmpresa::class)->establecer($this->empresaId);
        $folio = (string) $bloque->json('data.primer_folio');

        $op = sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49', 'folio_ticket' => $folio, 'latitud' => 19.43, 'longitud' => -99.13, 'precision_metros' => 8]);
        $r = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('aplicada')
            ->and($r->json('data.0.observaciones'))->toBe([])
            ->and($r->json('data.0.referencias.folio_ticket'))->toBe($folio)
            ->and($r->json('data.0.referencias.recibo_folio'))->not->toBeNull();

        $pago = Pago::query()->sole();
        expect($r->json('data.0.referencias.pago_uuid'))->toBe($pago->uuid)
            ->and($pago->estado)->toBe(EstadoPago::Aplicado)
            ->and($pago->origen_offline_uuid)->toBe($r->json('data.0.servidor_uuid'))
            ->and($pago->dispositivo_id)->toBe(sinDispositivo($this->gestor)->id)
            ->and($pago->operado_por)->toBe($this->gestor->id)
            ->and($pago->gestor_operativo_id)->toBe($this->gestor->id)
            ->and($pago->fecha_valor->toDateString())->toBe('2026-02-15')
            ->and((string) $pago->monto_aplicado)->toBe('888.49')
            ->and($pago->sesion_caja_id)->toBe($sesion->id);
        expect((string) SaldoCredito::query()->where('credito_id', $this->credito->id)->value('saldo_capital'))->toBe('9211.51');
        $mov = MovimientoCaja::query()->where('origen_tipo', 'pago')->where('origen_uuid', $pago->uuid)->sole();
        expect((string) $mov->monto)->toBe('888.49')->and($mov->sesion_id)->toBe($sesion->id);

        // Folio del ticket ligado a la operación (y, por sus referencias, al pago).
        $uso = DB::table('usos_folio_dispositivo')->where('folio', $folio)->sole();
        expect($uso->tipo_comprobante)->toBe('pago')->and($uso->operacion_uuid_cliente)->toBe($op['uuid_cliente'])
            ->and($pago->folio_ticket)->toBe($folio) // también en la fila del pago, junto con su dispositivo
            ->and(DB::table('usos_folio_dispositivo')->where('folio', $pago->folio_ticket)->value('operacion_uuid_cliente'))->toBe($op['uuid_cliente']);

        // Acuse perdido: el dispositivo reenvía el mismo lote dos veces.
        foreach (range(1, 2) as $_) {
            $otra = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();
            expect($otra->json('data.0.repetida'))->toBeTrue()
                ->and($otra->json('data.0.referencias.pago_uuid'))->toBe($pago->uuid);
        }
        expect(Pago::query()->count())->toBe(1)
            ->and(MovimientoCaja::query()->where('origen_tipo', 'pago')->count())->toBe(1)
            ->and((string) AplicacionPago::query()->sum('monto'))->toBe('888.49')
            ->and(DB::table('usos_folio_dispositivo')->count())->toBe(1);
    });

    it('cobro con la caja del gestor cerrada (en corte): entra a la sesión de continuidad, no se rechaza', function () {
        $caja = EscenarioCaja::caja(['fondo_fijo' => '0.00'], $this->c['sucursal']);
        $sesion = EscenarioCaja::abrir($caja, $this->gestor);
        app(ServicioSesionesCaja::class)->iniciarCorte($sesion->uuid, $this->gestor);

        $r = ppdSubir($this, [sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '500.00'])], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('aplicada_con_observacion')
            ->and(array_column($r->json('data.0.observaciones'), 'codigo'))->toBe(['cobro_en_continuidad']);
        $pago = Pago::query()->sole();
        $continuidad = SesionCaja::query()->findOrFail(MovimientoCaja::query()->where('origen_uuid', $pago->uuid)->sole()->sesion_id);
        expect($continuidad->es_continuidad)->toBeTrue()->and($continuidad->usuario_id)->toBe($this->gestor->id)
            ->and((string) $pago->monto_aplicado)->toBe('500.00');
    });

    it('cobro mayor al saldo: aplicada_con_observacion con el excedente a saldo a favor', function () {
        cajaAbiertaPagos($this->c, $this->gestor);
        $r = ppdSubir($this, [sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '10600.00'])], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('aplicada_con_observacion')
            ->and(array_column($r->json('data.0.observaciones'), 'codigo'))->toContain('excedente_a_saldo_a_favor');
        $pago = Pago::query()->sole();
        expect((string) $pago->monto_aplicado)->toBe('10100.00')->and((string) $pago->saldo_a_favor)->toBe('500.00')
            ->and((string) $pago->saldo_posterior)->toBe('0.00');
    });

    it('cobro a un crédito ya liquidado: queda completo como saldo a favor', function () {
        cajaAbiertaPagos($this->c, $this->gestor);
        ppdSubir($this, [sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '10100.00'])], $this->h, $this->empresaId)
            ->assertOk()->assertJsonPath('data.0.estado', 'aplicada');

        $r = ppdSubir($this, [sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '250.00'])], $this->h, $this->empresaId)->assertOk();
        expect($r->json('data.0.estado'))->toBe('aplicada_con_observacion')
            ->and(array_column($r->json('data.0.observaciones'), 'codigo'))->toContain('credito_liquidado');
        $pago = Pago::query()->where('uuid', $r->json('data.0.referencias.pago_uuid'))->sole();
        expect((string) $pago->monto_aplicado)->toBe('0.00')->and((string) $pago->saldo_a_favor)->toBe('250.00');
    });

    it('crédito desconocido: el cobro queda registrado en revisión con alerta, nada se pierde', function () {
        cajaAbiertaPagos($this->c, $this->gestor);
        $op = sinOp('pago', ['credito_uuid' => (string) Str::uuid7(), 'monto' => '300.00']);
        $r = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('en_revision')
            ->and(array_column($r->json('data.0.observaciones'), 'codigo'))->toBe(['credito_no_identificado']);
        $pago = Pago::query()->sole();
        expect($pago->estado)->toBe(EstadoPago::EnRevision)->and($pago->credito_id)->toBeNull()
            ->and((string) $pago->monto)->toBe('300.00')
            ->and($r->json('data.0.referencias.pago_uuid'))->toBe($pago->uuid);
        expect(sinOperacion($op['uuid_cliente'])->estado)->toBe('en_revision')
            ->and(DB::table('eventos_outbox')->where('tipo', 'sincronizacion.operacion_en_revision')->count())->toBe(1)
            ->and(MovimientoCaja::query()->where('origen_tipo', 'pago')->count())->toBe(0);
    });

    it('volante que cubre una ruta: el pago entra en la caja del volante con KPI gestor_operativo = volante', function () {
        $titular = otroUsuarioPagos($this->c);
        $volante = $this->gestor;
        $ruta = terRutaConCorredor($this->c['sucursal'], $titular);
        DB::table('creditos')->where('id', $this->credito->id)->update(['ruta_id' => $ruta->id]);
        $coberturas = app(ServicioCoberturas::class);
        $cobertura = $coberturas->crear($ruta, $volante, ['motivo' => 'vacaciones', 'desde' => CarbonImmutable::parse('2026-02-14 00:00:00')], $titular);
        $coberturas->autorizar($cobertura, otroUsuarioPagos($this->c));
        $sesionTitular = cajaAbiertaPagos($this->c, $titular)[1];
        [, $sesionVolante] = cajaAbiertaPagos($this->c, $volante);

        $r = ppdSubir($this, [sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => '888.49', 'ruta_uuid' => $ruta->uuid, 'cobertura_uuid' => $cobertura->uuid])], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('aplicada');
        $pago = Pago::query()->sole();
        expect($pago->gestor_operativo_id)->toBe($volante->id)
            ->and($pago->gestor_vigente_id)->toBe($titular->id)
            ->and($pago->ruta_id)->toBe($ruta->id)
            ->and($pago->cobertura_id)->toBe($cobertura->id)
            ->and($pago->sesion_caja_id)->toBe($sesionVolante->id);
        $mov = MovimientoCaja::query()->where('origen_uuid', $pago->uuid)->sole();
        expect($mov->sesion_id)->toBe($sesionVolante->id)->and($mov->sesion_id)->not->toBe($sesionTitular->id)
            ->and($mov->cobertura_id)->toBe($cobertura->id)->and($mov->ruta_id)->toBe($ruta->id);
        expect(AplicacionPago::query()->where('pago_id', $pago->id)->pluck('gestor_operativo_id')->unique()->all())->toBe([$volante->id]);
    });

    it('monto como número JSON (float): la operación se registra y queda en revisión, sin crear pago', function () {
        cajaAbiertaPagos($this->c, $this->gestor);
        $op = sinOp('pago', ['credito_uuid' => $this->credito->uuid, 'monto' => 888.49]);
        $r = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();

        expect($r->json('data.0.estado'))->toBe('en_revision')
            ->and($r->json('data.0.observaciones.0.codigo'))->toBe('carga_invalida')
            ->and($r->json('data.0.observaciones.0.mensaje'))->toContain('monto');
        $guardada = sinOperacion($op['uuid_cliente']);
        expect($guardada->tipo)->toBe('pago')
            ->and(json_decode((string) $guardada->carga, true)['monto'])->toBe(888.49)
            ->and(Pago::query()->count())->toBe(0);
    });
});

describe('desembolso_efectivo offline', function () {
    beforeEach(function () {
        $this->c = prepararDesembolsos($this);
        $this->empresaId = $this->c['empresa']->id;
        usuarioConPermisos($this->c['empresa'], sinPermisosGestor(), $this->c['sucursal'], $this->c['cajero']);
        $this->h = sinEncabezados($this->c['cajero'], $this->c['empresa']);
    });

    it('entrega de una solicitud autorizada: desembolso ejecutado desde la caja del gestor y crédito vigente; idempotente', function () {
        $s = autorizada($this->c);
        $op = sinOp('desembolso_efectivo', ['solicitud_desembolso_uuid' => $s->uuid, 'monto' => '9650.00', 'latitud' => 19.4, 'longitud' => -99.1]);

        $r = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();
        expect($r->json('data.0.estado'))->toBe('aplicada');
        $desembolso = Desembolso::query()->sole();
        expect($r->json('data.0.referencias.desembolso_uuid'))->toBe($desembolso->uuid)
            ->and($r->json('data.0.referencias.credito_uuid'))->toBe(creditoDe($s)->uuid)
            ->and($desembolso->canal)->toBe('campo')
            ->and($desembolso->uuid_operacion_campo)->toBe($r->json('data.0.servidor_uuid'))
            ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Ejecutada)
            ->and(creditoDe($s)->estado)->toBe(EstadoCredito::Vigente);
        $mov = MovimientoCaja::query()->where('origen_tipo', 'desembolso')->sole();
        expect((string) $mov->monto)->toBe('9650.00')->and($mov->sesion_id)->toBe(sesionDe($this->c)->id);

        ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk()->assertJsonPath('data.0.repetida', true);
        expect(Desembolso::query()->count())->toBe(1)->and(RecepcionDesembolsoCampo::query()->count())->toBe(1);
    });

    it('entrega de una solicitud NO autorizada: queda registrada en revisión (control del proceso), sin ejecutar', function () {
        $s = solicitudDesembolso($this->c);
        $op = sinOp('desembolso_efectivo', ['solicitud_desembolso_uuid' => $s->uuid, 'monto' => '9650.00']);

        $r = ppdSubir($this, [$op], $this->h, $this->empresaId)->assertOk();
        expect($r->json('data.0.estado'))->toBe('en_revision')
            ->and($r->json('data.0.observaciones.0.codigo'))->toBe('estado_no_ejecutable')
            ->and($r->json('data.0.referencias.recepcion_uuid'))->not->toBeNull();
        expect(Desembolso::query()->count())->toBe(0)
            ->and(RecepcionDesembolsoCampo::query()->sole()->monto_entregado->__toString())->toBe('9650.00')
            ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Pendiente)
            ->and(sinOperacion($op['uuid_cliente'])->estado)->toBe('en_revision')
            ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.entrega_campo_en_revision')->count())->toBe(1);
    });
});
