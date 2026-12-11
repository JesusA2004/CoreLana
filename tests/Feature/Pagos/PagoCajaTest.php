<?php

use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Pagos\Trabajos\GenerarPdfRecibo;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
});

it('pago en caja de extremo a extremo: aplica la cuota 1 exacta, registra caja, recibo, póliza y eventos', function () {
    Queue::fake();
    [$caja, $sesion] = cajaAbiertaPagos($this->c);
    $antes = SaldoCredito::query()->where('credito_id', $this->credito->id)->value('saldo_total');

    $r = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '888.49', $this->c['usuario']));

    // Cuota 1 a mano: interés 10,000 × 1 % = 100.00; capital 888.49 − 100.00 = 788.49.
    $pago = $r->pago->fresh();
    expect($r->estado)->toBe('aplicado')
        ->and($pago->estado)->toBe(EstadoPago::Aplicado)
        ->and((string) $pago->monto_aplicado)->toBe('888.49')
        ->and((string) $pago->saldo_a_favor)->toBe('0.00')
        ->and((string) $pago->saldo_anterior)->toBe((string) $antes)
        ->and((string) $pago->saldo_anterior->minus($pago->saldo_posterior))->toBe('888.49')
        ->and($pago->caja_id)->toBe($caja->id)
        ->and($pago->sesion_caja_id)->toBe($sesion->id)
        ->and($pago->poliza_uuid)->not->toBeNull();

    $aplicaciones = AplicacionPago::query()->where('pago_id', $pago->id)->orderBy('id')->get()
        ->map(fn ($a) => [$a->numero_cuota, $a->categoria, (string) $a->monto, $a->tramo])->all();
    expect($aplicaciones)->toBe([[1, 'interes_ordinario', '100.00', 'S'], [1, 'capital', '788.49', 'S']]);
    expect((string) SaldoCredito::query()->where('credito_id', $this->credito->id)->value('saldo_capital'))->toBe('9211.51');

    $mov = MovimientoCaja::query()->where('origen_tipo', 'pago')->where('origen_uuid', $pago->uuid)->sole();
    expect((string) $mov->monto)->toBe('888.49')->and($mov->sesion_id)->toBe($sesion->id);

    $recibo = Recibo::query()->where('pago_id', $pago->id)->sole();
    expect($r->reciboFolio)->toBe($recibo->folio)
        ->and($recibo->datos['pago']['monto_letras'])->toBe('OCHOCIENTOS OCHENTA Y OCHO PESOS 49/100 M.N.')
        ->and($recibo->datos['desglose'])->toEqual([['concepto' => 'Capital', 'monto' => '788.49'], ['concepto' => 'Interés ordinario', 'monto' => '100.00']]);
    Queue::assertPushedOn('documentos', GenerarPdfRecibo::class);

    // Póliza balanceada: caja (1.1.01) contra cartera e ingresos.
    $partidas = DB::table('partidas_contables as p')->join('polizas as po', 'po.id', '=', 'p.poliza_id')
        ->join('cuentas_contables as cu', 'cu.id', '=', 'p.cuenta_id')
        ->where('po.uuid', $pago->poliza_uuid)->selectRaw('SUM(p.cargo)::text AS d, SUM(p.abono)::text AS h, SUM(CASE WHEN cu.codigo = ? THEN p.cargo ELSE 0 END)::text AS caja', [$caja->cuenta_contable_efectivo])->first();
    expect($partidas->d)->toBe('888.49')->and($partidas->h)->toBe('888.49')->and($partidas->caja)->toBe('888.49');

    $evento = DB::table('eventos_outbox')->where('tipo', 'pagos.pago_aplicado')->sole();
    $carga = json_decode($evento->carga, true);
    $llaves = array_keys($carga);
    sort($llaves);
    expect($llaves)->toBe(['cliente_persona_id', 'credito_folio', 'credito_uuid', 'fecha', 'folio_recibo', 'monto', 'pago_uuid', 'recibo_uuid'])
        ->and($carga['monto'])->toBe('888.49')->and($carga['fecha'])->toBe('2026-02-15')
        ->and($carga['credito_folio'])->toBe($this->credito->numero_contrato);
    expect(DB::table('eventos_outbox')->whereIn('tipo', ['pagos.pago_registrado', 'pagos.recibo_emitido'])->count())->toBe(2);
    expect(DB::table('bitacoras_auditoria')->where('accion', 'pagos.pago.aplicado')->count())->toBe(1);
});

it('excedente sobre la deuda total: aplica con observación y el sobrante queda como saldo a favor', function () {
    cajaAbiertaPagos($this->c);
    // Liquidación al 2026-02-15 (a mano): capital 10,000.00 + interés del primer periodo 100.00 = 10,100.00.
    $r = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '10600.00', $this->c['usuario']));
    $pago = $r->pago->fresh();

    expect($pago->estado)->toBe(EstadoPago::AplicadoConObservacion)
        ->and(array_column($pago->observaciones, 'codigo'))->toContain('excedente_a_saldo_a_favor')
        ->and((string) $pago->saldo_a_favor)->toBe('500.00')
        ->and((string) $pago->monto_aplicado)->toBe('10100.00')
        ->and((string) $pago->saldo_posterior)->toBe('0.00');
    expect((string) AplicacionPago::query()->where('pago_id', $pago->id)->where('es_excedente', true)->sum('monto'))->toBe('500.00')
        ->and((string) AplicacionPago::query()->where('pago_id', $pago->id)->sum('monto'))->toBe('10600.00');
});

it('pago a un crédito liquidado: no se rechaza, queda completo como saldo a favor con observación', function () {
    cajaAbiertaPagos($this->c);
    app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '10100.00', $this->c['usuario'])); // liquida

    $r = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '250.00', $this->c['usuario']));
    $pago = $r->pago->fresh();
    expect($pago->estado)->toBe(EstadoPago::AplicadoConObservacion)
        ->and(array_column($pago->observaciones, 'codigo'))->toContain('credito_liquidado')
        ->and((string) $pago->monto_aplicado)->toBe('0.00')
        ->and((string) $pago->saldo_a_favor)->toBe('250.00');
    expect(Pago::query()->count())->toBe(2);
});

it('rechaza montos float o con más de dos decimales antes de persistir', function () {
    cajaAbiertaPagos($this->c);
    expect(fn () => app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, 888.49, $this->c['usuario'])))
        ->toThrow(ErrorPago::class);
    expect(fn () => app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '1.234', $this->c['usuario'])))
        ->toThrow(ErrorPago::class);
    expect(Pago::query()->count())->toBe(0);
});
