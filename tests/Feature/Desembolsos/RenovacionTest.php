<?php

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Desembolsos\Datos\DatosDescuentoManual;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\LiquidacionDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Personas\Modelos\Cliente;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Renovación con liquidación del crédito anterior (cálculo a mano):
 *  Crédito anterior: 10,000.00 al 12 % anual, 12 mensualidades, desembolsado 2026-01-15.
 *    Cuota 1 (vence 2026-02-15): interés 10,000 × 0.01 = 100.00; capital 888.49 − 100.00 = 788.49.
 *    Liquidación al 2026-02-15 = cuota 1 (888.49) + capital restante (10,000 − 788.49 = 9,211.51) = 10,100.00.
 *  Crédito nuevo: 15,000.00 → apertura 300.00 (2 %) + seguro 150.00 + liquidación 10,100.00 = 10,550.00;
 *    neto entregado = 15,000.00 − 10,550.00 = 4,450.00 (por cheque, sin caja).
 */

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->solicitudes = app(ServicioSolicitudesDesembolso::class);
    $this->cuenta = cuentaBancariaDesembolsos();
    $this->cliente = clienteOriginacion($this->c['sucursal']);
    $anterior = desCreditoPendiente($this->c, $this->cliente);
    $this->anterior = app(ServicioCredito::class)->activar($anterior->uuid, '2026-01-15', (string) Str::uuid7(), $this->c['usuario']);
});

function renovacion(array $c, Cliente $cliente, Credito $anterior, $cuenta): SolicitudDesembolso
{
    $s = solicitudDesembolso($c, ['monto' => '15000.00', 'origen_credito' => 'renovacion', 'fecha_desembolso_estimada' => '2026-02-15'], $cliente);
    $servicio = app(ServicioSolicitudesDesembolso::class);
    $servicio->actualizarEntrega($s, ['metodo' => 'cheque', 'cuenta_bancaria' => $cuenta->uuid], $c['usuario']);
    $servicio->agregarDescuento($s->fresh(), new DatosDescuentoManual(TipoDescuento::LiquidacionCredito, creditoLiquidarUuid: $anterior->uuid), $c['usuario']);

    return $s->fresh();
}

it('liquida exactamente el crédito anterior con un pago DESCUENTO y registra la relación', function () {
    $s = renovacion($this->c, $this->cliente, $this->anterior, $this->cuenta);
    expect($s->origen_credito)->toBe('renovacion')
        ->and((string) $s->total_descuentos)->toBe('10550.00')
        ->and((string) $s->neto_a_entregar)->toBe('4450.00');

    $s = $this->solicitudes->autorizar($s, $this->c['autorizador_usuario']);
    $r = app(ServicioDesembolsos::class)->ejecutarDocumento($s, $this->c['cajero'], claveIdempotencia(), 'CHQ-77', '2026-02-15');

    expect($r->estado)->toBe('ejecutada')->and($r->montoNeto)->toBe('4450.00');
    $anterior = $this->anterior->fresh();
    expect($anterior->estado)->toBe(EstadoCredito::Liquidado);
    $mov = DB::table('movimientos_credito')->where('credito_id', $anterior->id)->where('tipo', 'pago')->sole();
    expect((string) $mov->monto)->toBe('10100.00')
        ->and($mov->clase_transaccion)->toBe('DESCUENTO')
        ->and($mov->operacion)->toBe('refinanciamiento')
        ->and($mov->origen_tipo)->toBe('desembolso_refinanciamiento');

    $d = Desembolso::query()->where('uuid', $r->desembolsoUuid)->firstOrFail();
    $l = LiquidacionDesembolso::query()->where('desembolso_id', $d->id)->sole();
    expect($l->credito_anterior_id)->toBe($anterior->id)
        ->and($l->credito_nuevo_id)->toBe($s->credito_id)
        ->and($l->tipo_relacion)->toBe('renueva')
        ->and((string) $l->monto)->toBe('10100.00')
        ->and($l->liquidado)->toBeTrue()
        ->and((string) $d->descuento_refinanciamiento)->toBe('10100.00')
        ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.credito_liquidado_por_renovacion')->count())->toBe(1);

    // Póliza del nuevo: la liquidación va a la cuenta puente 2.3.05, que el pago DESCUENTO del anterior cancela.
    $partidas = partidasPoliza('desembolso.ejecutado', $d->uuid);
    expect($partidas['1.2.01'])->toBe(['cargo' => '15000.00', 'abono' => '0.00'])
        ->and($partidas['2.3.05'])->toBe(['cargo' => '0.00', 'abono' => '10100.00'])
        ->and($partidas['1.1.02'])->toBe(['cargo' => '10550.00', 'abono' => '15000.00']);
});

it('si la liquidación cambió a la fecha de ejecución exige recotizar con nueva ronda de autorización', function () {
    $s = renovacion($this->c, $this->cliente, $this->anterior, $this->cuenta);
    $s = $this->solicitudes->autorizar($s, $this->c['autorizador_usuario']);

    // Ejecutar un mes después: la cotización ya no es 10,100.00.
    expect(fn () => app(ServicioDesembolsos::class)->ejecutarDocumento($s, $this->c['cajero'], claveIdempotencia(), 'CHQ-78', '2026-03-15'))
        ->toThrow(ErrorDesembolso::class, 'recotice');
    expect($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Autorizada)
        ->and($this->anterior->fresh()->estado)->toBe(EstadoCredito::Vigente);

    $s = $this->solicitudes->recotizar($s->fresh(), '2026-03-15', $this->c['usuario']);
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Pendiente)->and($s->ronda_autorizacion)->toBe(2);
    $cotizado = app(ServicioCredito::class)->cotizarLiquidacion($this->anterior->uuid, '2026-03-15')['total'];
    expect((string) $s->neto_a_entregar)->toBe(bcsub('14550.00', (string) $cotizado, 2));
});

it('no liquida créditos de otra persona ni el mismo crédito dos veces', function () {
    $otro = solicitudDesembolso($this->c, ['origen_credito' => 'renovacion']);
    expect(fn () => $this->solicitudes->agregarDescuento($otro, new DatosDescuentoManual(TipoDescuento::LiquidacionCredito, creditoLiquidarUuid: $this->anterior->uuid), $this->c['usuario']))
        ->toThrow(ErrorDesembolso::class, 'otra persona');

    $s = renovacion($this->c, $this->cliente, $this->anterior, $this->cuenta);
    expect(fn () => $this->solicitudes->agregarDescuento($s, new DatosDescuentoManual(TipoDescuento::LiquidacionCredito, creditoLiquidarUuid: $this->anterior->uuid), $this->c['usuario']))
        ->toThrow(ErrorDesembolso::class);
});
