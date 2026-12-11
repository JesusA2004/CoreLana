<?php

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Escuchas\IncorporarLiquidacionesReestructura;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Reestructuras\Acciones\AplicarReestructura;
use App\Dominios\Reestructuras\Acciones\ConfigurarPoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';
require_once __DIR__.'/../Reestructuras/Soporte/apoyo.php';

/*
 * Renovación autorizada y aplicada en Reestructuras (ConsultaLiquidacionesRenovacion), ejecutada por Desembolsos.
 * Cálculo a mano (igual que RenovacionTest): crédito anterior 10,000 @ 1 % mensual desembolsado 2026-01-15;
 * liquidación al 2026-02-15 = cuota 1 (888.49) + capital restante 9,211.51 = 10,100.00.
 * Crédito nuevo 15,000: apertura 300 + seguro 150 + liquidación 10,100 = 10,550 → neto 4,450.00.
 */

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    app(ConfigurarPoliticaReestructura::class)->ejecutar(['requiere_evaluacion_riesgo' => false, 'limite_dual_condonacion' => '1000.00', 'limite_dual_castigo' => '0.00'], $this->c['usuario']);
    $this->cliente = clienteOriginacion($this->c['sucursal']);
    $anterior = desCreditoPendiente($this->c, $this->cliente);
    $this->anterior = app(ServicioCredito::class)->activar($anterior->uuid, '2026-01-15', (string) Str::uuid7(), $this->c['usuario']);
});

function desAplicarRenovacion(array $c, $anterior, string $creditoNuevoUuid): void
{
    Carbon::setTestNow('2026-02-15 10:00:00');
    $s = hastaAutorizada($c, solicitudR($c, 'renovacion', $anterior, ['fecha_efectiva' => '2026-02-15', 'dinero_nuevo' => '4900.00', 'nuevo_plazo' => 12]));
    app(AplicarReestructura::class)->ejecutar($s, $c['usuario'], ['credito_nuevo' => $creditoNuevoUuid]);
}

function desEventoLiquidacionPendiente(int $empresaId): EventoOutbox
{
    $e = DB::table('eventos_outbox')->where('tipo', 'reestructuras.liquidacion_pendiente')->orderByDesc('id')->first();

    return new EventoOutbox($e->uuid, $empresaId, $e->tipo, 'solicitud_reestructura', (int) $e->agregado_id, json_decode((string) $e->carga, true), null);
}

it('incorpora la liquidación de Reestructuras a la solicitud y al ejecutar marca la relación liquidada', function () {
    $s = solicitudDesembolso($this->c, ['monto' => '15000.00', 'origen_credito' => 'renovacion', 'fecha_desembolso_estimada' => '2026-02-15'], $this->cliente);
    expect((string) $s->neto_a_entregar)->toBe('14550.00');

    desAplicarRenovacion($this->c, $this->anterior, creditoDe($s)->uuid);
    $escucha = app(IncorporarLiquidacionesReestructura::class);
    $evento = desEventoLiquidacionPendiente($this->c['empresa']->id);
    $escucha->handle($evento);
    $escucha->handle($evento); // idempotente

    $s->refresh();
    $liq = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('tipo', TipoDescuento::LiquidacionCredito->value)->sole();
    expect($liq->origen)->toBe('reestructura')
        ->and((string) $liq->monto)->toBe('10100.00')
        ->and($liq->credito_liquidado_id)->toBe($this->anterior->id)
        ->and((string) $s->total_descuentos)->toBe('10550.00')
        ->and((string) $s->neto_a_entregar)->toBe('4450.00');

    app(ServicioSolicitudesDesembolso::class)->actualizarEntrega($s, ['metodo' => 'cheque', 'cuenta_bancaria' => cuentaBancariaDesembolsos()->uuid], $this->c['usuario']);
    $s = app(ServicioSolicitudesDesembolso::class)->autorizar($s->fresh(), $this->c['autorizador_usuario']);
    $r = app(ServicioDesembolsos::class)->ejecutarDocumento($s, $this->c['cajero'], claveIdempotencia(), 'CHQ-90', '2026-02-15');

    expect($r->estado)->toBe('ejecutada')->and($r->montoNeto)->toBe('4450.00')
        ->and($this->anterior->fresh()->estado)->toBe(EstadoCredito::Liquidado);
    $mov = DB::table('movimientos_credito')->where('credito_id', $this->anterior->id)->where('tipo', 'pago')->sole();
    $rel = RelacionCredito::query()->where('credito_origen_id', $this->anterior->id)->where('credito_destino_id', $s->credito_id)->sole();
    expect((string) $rel->monto_liquidado)->toBe('10100.00')
        ->and($rel->movimiento_liquidacion_uuid)->toBe($mov->uuid)
        ->and($rel->liquidado_en)->not->toBeNull()
        ->and(DB::table('eventos_outbox')->where('tipo', 'reestructuras.credito_anterior_liquidado')->count())->toBe(1);
});

it('si la renovación se aplicó antes de crear la solicitud, el alta ya trae la liquidación', function () {
    $nuevo = desCreditoPendiente($this->c, $this->cliente, ['monto' => '15000.00', 'origen_credito' => 'renovacion', 'fecha_desembolso_estimada' => '2026-02-15']);
    desAplicarRenovacion($this->c, $this->anterior, $nuevo->uuid);

    $sc = DB::table('solicitudes_credito')->where('id', $nuevo->solicitud_credito_id)->value('uuid');
    $s = app(ServicioSolicitudesDesembolso::class)->crearDesdeSolicitudCredito($sc);

    expect($s)->toBeInstanceOf(SolicitudDesembolso::class)
        ->and((string) $s->fresh()->neto_a_entregar)->toBe('4450.00')
        ->and(DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('origen', 'reestructura')->count())->toBe(1);
});
