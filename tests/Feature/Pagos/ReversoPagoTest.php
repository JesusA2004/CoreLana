<?php

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Enums\EstadoReversoPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Pagos\Servicios\ServicioReversosPago;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    [$this->caja, $this->sesion] = cajaAbiertaPagos($this->c);
});

/** @return array<string, string> */
function fotoSaldos(int $creditoId): array
{
    $s = SaldoCredito::query()->where('credito_id', $creditoId)->firstOrFail();

    return ['total' => (string) $s->saldo_total, 'capital' => (string) $s->saldo_capital, 'interes' => (string) $s->saldo_interes,
        'pagado' => (string) $s->total_pagado, 'a_favor' => (string) $s->saldo_a_favor, 'cuotas_pagadas' => (string) $s->cuotas_pagadas];
}

it('reverso con autorización dual: restaura exactamente saldos, cuotas y caja; compensa aplicaciones', function () {
    $antes = fotoSaldos($this->credito->id);
    $cuotasAntes = saldosCuotas($this->credito);
    $pago = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '1000.00', $this->c['usuario']))->pago;
    expect(fotoSaldos($this->credito->id))->not->toBe($antes);

    $servicio = app(ServicioReversosPago::class);
    $reverso = $servicio->solicitar($pago->uuid, 'Cobro duplicado por error de captura', $this->c['usuario']);

    // El mismo usuario no puede autorizar su propia solicitud (segregación).
    expect(fn () => $servicio->autorizar($reverso->uuid, $this->c['usuario']))->toThrow(ErrorPago::class);

    $autoriza = otroUsuarioPagos($this->c);
    $ejecutado = $servicio->autorizar($reverso->uuid, $autoriza);

    expect($ejecutado->estado)->toBe(EstadoReversoPago::Ejecutado)
        ->and($ejecutado->autorizado_por)->toBe($autoriza->id)
        ->and($ejecutado->folio)->not->toBeNull()
        ->and($pago->fresh()->estado)->toBe(EstadoPago::Reversado)
        ->and(fotoSaldos($this->credito->id))->toBe($antes)
        ->and(saldosCuotas($this->credito))->toBe($cuotasAntes);

    // Aplicaciones: originales + negadas = 0 por concepto.
    expect((string) AplicacionPago::query()->where('pago_id', $pago->id)->sum('monto'))->toBe('0.00')
        ->and(AplicacionPago::query()->where('pago_id', $pago->id)->where('clase_transaccion', 'REVERSO')->count())
        ->toBe(AplicacionPago::query()->where('pago_id', $pago->id)->where('clase_transaccion', 'PAGO')->count());

    // Caja: el ingreso tiene su reverso y el efectivo esperado vuelve a 0.00.
    expect(MovimientoCaja::query()->where('origen_uuid', $pago->uuid)->where('tipo', TipoMovimientoCaja::IngresoPago->value)->count())->toBe(1)
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesion->fresh()))->toBe('0.00');

    expect(DB::table('eventos_outbox')->where('tipo', 'pagos.pago_reversado')->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'pagos.pago.reversado')->count())->toBe(1);

    // Idempotente: autorizar de nuevo devuelve el mismo reverso; un pago reversado no admite otro reverso.
    expect($servicio->autorizar($reverso->uuid, $autoriza)->id)->toBe($reverso->id);
    expect(fn () => $servicio->solicitar($pago->uuid, 'Otro intento de reverso', $this->c['usuario']))->toThrow(ErrorPago::class);
});

it('el autorizador sin permiso pagos.reverso.autorizar no ejecuta el reverso', function () {
    $pago = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '200.00', $this->c['usuario']))->pago;
    $reverso = app(ServicioReversosPago::class)->solicitar($pago->uuid, 'Monto mal capturado', $this->c['usuario']);
    $sinPermiso = otroUsuarioPagos($this->c);
    $this->c['autorizador']->denegadosPorUsuario[$sinPermiso->id] = [Permisos::REVERSO_AUTORIZAR];

    expect(fn () => app(ServicioReversosPago::class)->autorizar($reverso->uuid, $sinPermiso))->toThrow(AuthorizationException::class);
    expect($pago->fresh()->estado)->toBe(EstadoPago::Aplicado)->and($reverso->fresh()->estado)->toBe(EstadoReversoPago::Solicitado);
});

it('un reverso rechazado deja el pago intacto', function () {
    $pago = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '200.00', $this->c['usuario']))->pago;
    $reverso = app(ServicioReversosPago::class)->solicitar($pago->uuid, 'Monto mal capturado', $this->c['usuario']);
    app(ServicioReversosPago::class)->rechazar($reverso->uuid, otroUsuarioPagos($this->c), 'El pago es correcto');
    expect($reverso->fresh()->estado)->toBe(EstadoReversoPago::Rechazado)->and($pago->fresh()->estado)->toBe(EstadoPago::Aplicado);
});
