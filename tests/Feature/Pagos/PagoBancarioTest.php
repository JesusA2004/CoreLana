<?php

use App\Dominios\Pagos\Datos\DatosPagoBancario;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Escuchas\RegistrarConciliacionPagos;
use App\Dominios\Pagos\Escuchas\RegistrarPagosReferenciados;
use App\Dominios\Pagos\Modelos\ConciliacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Servicios\FuentePagosConciliables;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Dominios\Tesoreria\Servicios\ImportadorEstadoCuenta;
use App\Dominios\Tesoreria\Servicios\ServicioMovimientos;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';
require_once __DIR__.'/../Tesoreria/Soporte/ayudantes.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    $this->cuenta = cuentaPrueba();
    $this->referencia = app(GeneradorReferenciaPago::class)->generar('credito', $this->credito->id, $this->credito->uuid)->referencia;
});

function abonoBancario($cuenta, string $monto, ?string $referencia)
{
    return app(ServicioMovimientos::class)->registrar($cuenta, ['fecha_operacion' => '2026-02-15', 'abono' => $monto, 'referencia' => $referencia, 'concepto' => 'DEPOSITO']);
}

it('pago bancario por referencia: identifica el crédito, aplica sin caja y se ofrece a conciliación', function () {
    $mov = abonoBancario($this->cuenta, '888.49', $this->referencia);

    $r = app(ServicioPagos::class)->registrarPagoBancario(new DatosPagoBancario($mov->uuid));
    $pago = $r->pago->fresh();

    expect($pago->estado)->toBe(EstadoPago::Aplicado)
        ->and($pago->credito_id)->toBe($this->credito->id)
        ->and($pago->canal->value)->toBe('banco')
        ->and($pago->caja_id)->toBeNull()
        ->and($pago->cuenta_bancaria_id)->toBe($this->cuenta->id)
        ->and((string) $pago->monto_aplicado)->toBe('888.49')
        ->and($pago->fecha_valor->toDateString())->toBe('2026-02-15');

    // Idempotente por movimiento bancario.
    $otra = app(ServicioPagos::class)->registrarPagoBancario(new DatosPagoBancario($mov->uuid));
    expect($otra->repetido)->toBeTrue()->and(Pago::query()->count())->toBe(1);

    $candidatas = iterator_to_array(app(FuentePagosConciliables::class)->candidatas($this->cuenta->id, CarbonImmutable::parse('2026-02-01'), CarbonImmutable::parse('2026-02-28')));
    expect($candidatas)->toHaveCount(1)->and((string) $candidatas[0]->monto)->toBe('888.49')->and($candidatas[0]->uuid)->toBe($pago->uuid);

    // Conciliación (evento de Tesorería) → conciliaciones_pago; deshacerla la marca deshecha.
    $conciliacion = (string) Str::uuid7();
    $escucha = app(RegistrarConciliacionPagos::class);
    $escucha->handle(new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'tesoreria.movimiento_conciliado', 'conciliacion_bancaria', 1,
        ['conciliacion_uuid' => $conciliacion, 'operaciones' => [['tipo' => 'pago', 'uuid' => $pago->uuid, 'monto' => '888.49']]], null));
    expect(ConciliacionPago::query()->where('pago_id', $pago->id)->value('estado'))->toBe('conciliada');
    $escucha->handle(new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'tesoreria.conciliacion_deshecha', 'conciliacion_bancaria', 1,
        ['conciliacion_uuid' => $conciliacion, 'operaciones' => [['tipo' => 'pago', 'uuid' => $pago->uuid]]], null));
    expect(ConciliacionPago::query()->where('pago_id', $pago->id)->value('estado'))->toBe('deshecha');
});

it('abono con referencia desconocida: el pago se registra en revisión, nunca se pierde', function () {
    $mov = abonoBancario($this->cuenta, '450.00', 'REF-INEXISTENTE-9');
    $r = app(ServicioPagos::class)->registrarPagoBancario(new DatosPagoBancario($mov->uuid));
    expect($r->estado)->toBe('en_revision')
        ->and($r->pago->credito_id)->toBeNull()
        ->and((string) $r->pago->monto)->toBe('450.00')
        ->and($r->pago->observaciones[0]['codigo'])->toBe('credito_no_identificado');
});

it('al importar un estado de cuenta, los abonos con referencia de crédito se registran solos como pagos', function () {
    $layout = layoutCsv();
    $ruta = csvTemporal([
        ['15/02/2026', 'DEPOSITO REFERENCIADO', $this->referencia, '', '888.49', '888.49'],
        ['15/02/2026', 'DEPOSITO SIN REFERENCIA', '', '', '100.00', '988.49'],
    ]);
    app(ImportadorEstadoCuenta::class)->importar($this->cuenta, $layout, $ruta, 'febrero.csv');
    $evento = DB::table('eventos_outbox')->where('tipo', 'tesoreria.estado_cuenta_importado')->sole();

    $escucha = app(RegistrarPagosReferenciados::class);
    $e = new EventoOutbox($evento->uuid, $this->c['empresa']->id, $evento->tipo, $evento->agregado_tipo, (int) $evento->agregado_id, json_decode($evento->carga, true), null);
    $escucha->handle($e);
    $escucha->handle($e); // reentrega del evento: sin duplicados

    expect(Pago::query()->count())->toBe(1)
        ->and((string) Pago::query()->sole()->monto_aplicado)->toBe('888.49');
});
