<?php

use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Pagos\Datos\DatosPagoCampo;
use App\Dominios\Pagos\Datos\ResultadoPago;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja;

require_once __DIR__.'/Soporte/apoyo.php';
require_once __DIR__.'/../Rutas/Soporte/escenario.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    $this->gestor = otroUsuarioPagos($this->c);
});

function cobroCampo(array $c, User $gestor, string $creditoUuid, string $monto, ?string $origen = null): ResultadoPago
{
    return app(ServicioPagos::class)->registrarPagoCampo(new DatosPagoCampo(
        monto: $monto, fechaValor: '2026-02-15', operador: $gestor, origenOfflineUuid: $origen ?? (string) Str::uuid7(),
        creditoUuid: $creditoUuid, capturadoEn: CarbonImmutable::parse('2026-02-15 09:30:00'),
    ));
}

it('cobro de campo con la caja del gestor cerrada: entra a su sesión de continuidad y queda aplicado con observación', function () {
    $caja = EscenarioCaja::caja(['fondo_fijo' => '0.00'], $this->c['sucursal']);
    $sesion = EscenarioCaja::abrir($caja, $this->gestor);
    app(ServicioSesionesCaja::class)->iniciarCorte($sesion->uuid, $this->gestor); // caja en corte: no admite operación normal

    $r = cobroCampo($this->c, $this->gestor, $this->credito->uuid, '888.49');
    $pago = $r->pago->fresh();

    expect($pago->estado)->toBe(EstadoPago::AplicadoConObservacion)
        ->and(array_column($pago->observaciones, 'codigo'))->toBe(['cobro_en_continuidad'])
        ->and((string) $pago->monto_aplicado)->toBe('888.49');
    $mov = MovimientoCaja::query()->where('origen_uuid', $pago->uuid)->sole();
    $continuidad = SesionCaja::query()->findOrFail($mov->sesion_id);
    expect($continuidad->es_continuidad)->toBeTrue()
        ->and($continuidad->usuario_id)->toBe($this->gestor->id)
        ->and($pago->sesion_caja_id)->toBe($continuidad->id);
    expect(DB::table('eventos_outbox')->where('tipo', 'caja.cobro_en_continuidad')->count())->toBe(1);
});

it('reintentar el mismo cobro offline (mismo uuid) devuelve el mismo pago sin duplicar saldo ni caja', function () {
    cajaAbiertaPagos($this->c, $this->gestor);
    $origen = (string) Str::uuid7();
    $primero = cobroCampo($this->c, $this->gestor, $this->credito->uuid, '500.00', $origen);
    $segundo = cobroCampo($this->c, $this->gestor, $this->credito->uuid, '500.00', strtoupper($origen));

    expect($segundo->repetido)->toBeTrue()
        ->and($segundo->pago->id)->toBe($primero->pago->id)
        ->and($segundo->reciboFolio)->toBe($primero->reciboFolio)
        ->and(Pago::query()->count())->toBe(1)
        ->and(MovimientoCaja::query()->where('origen_tipo', 'pago')->count())->toBe(1)
        ->and((string) AplicacionPago::query()->sum('monto'))->toBe('500.00');
});

it('contrato desconocido: el cobro no se pierde, queda en revisión y un supervisor lo aplica al crédito correcto', function () {
    cajaAbiertaPagos($this->c, $this->gestor);
    $r = app(ServicioPagos::class)->registrarPagoCampo(new DatosPagoCampo(
        monto: '300.00', fechaValor: '2026-02-15', operador: $this->gestor, origenOfflineUuid: (string) Str::uuid7(), numeroContrato: 'NO-EXISTE-1',
    ));
    expect($r->estado)->toBe('en_revision')
        ->and($r->pago->credito_id)->toBeNull()
        ->and($r->pago->numero_contrato_capturado)->toBe('NO-EXISTE-1')
        ->and(DB::table('eventos_outbox')->where('tipo', 'pagos.pago_en_revision')->count())->toBe(1);

    $supervisor = otroUsuarioPagos($this->c);
    $resuelto = app(ServicioPagos::class)->aplicarEnRevision($r->pago->uuid, $supervisor, $this->credito->uuid);
    expect($resuelto->pago->fresh()->estado)->toBe(EstadoPago::AplicadoConObservacion)
        ->and(array_column($resuelto->observaciones, 'codigo'))->toContain('credito_no_identificado', 'resuelto_en_revision')
        ->and((string) $resuelto->pago->fresh()->monto_aplicado)->toBe('300.00');
});

it('atribución KPI con volante: gestor operativo = volante, gestor vigente = titular de la ruta', function () {
    $titular = otroUsuarioPagos($this->c);
    $volante = $this->gestor;
    $ruta = terRutaConCorredor($this->c['sucursal'], $titular);
    DB::table('creditos')->where('id', $this->credito->id)->update(['ruta_id' => $ruta->id]);
    $coberturas = app(ServicioCoberturas::class);
    $cobertura = $coberturas->crear($ruta, $volante, ['motivo' => 'vacaciones', 'desde' => CarbonImmutable::parse('2026-02-14 00:00:00')], $titular);
    $coberturas->autorizar($cobertura, otroUsuarioPagos($this->c));
    cajaAbiertaPagos($this->c, $volante);

    $pago = cobroCampo($this->c, $volante, $this->credito->uuid, '888.49')->pago->fresh();

    expect($pago->ruta_id)->toBe($ruta->id)
        ->and($pago->gestor_operativo_id)->toBe($volante->id)
        ->and($pago->gestor_vigente_id)->toBe($titular->id)
        ->and($pago->cobertura_id)->toBe($cobertura->id);
    expect(AplicacionPago::query()->where('pago_id', $pago->id)->pluck('gestor_operativo_id')->unique()->all())->toBe([$volante->id]);
    $mov = MovimientoCaja::query()->where('origen_uuid', $pago->uuid)->sole();
    expect($mov->cobertura_id)->toBe($cobertura->id)->and($mov->ruta_id)->toBe($ruta->id);
});
