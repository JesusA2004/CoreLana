<?php

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Servicios\FuenteGastosConciliables;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Pago de gastos: efectivo desde la caja propia (vía ServicioCaja) o banco; contabilidad con IVA
| (importes esperados calculados a mano) y reversos. Usa el autorizador falso de Caja para aislar
| las reglas de permisos (cubiertas con el Autorizador real en AutorizacionGastosTest).
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = C::autorizador();
    $this->sucursal = E::sucursal();
    $this->caja = C::caja(['fondo_fijo' => '2000.00', 'limite_efectivo' => '10000.00'], $this->sucursal);
    $this->cajero = User::factory()->create();
    $this->solicitante = User::factory()->create();
    $this->gerente = User::factory()->create();
    $this->sesion = C::abrir($this->caja, $this->cajero, '2000.00');
    $this->servicio = app(ServicioGastos::class);

    // Gasto autorizado listo para pagar: subtotal 1000.00 + IVA 160.00 = 1160.00.
    $this->autorizado = function (string $subtotal = '1000.00', string $iva = '160.00', MedioPagoGasto $medio = MedioPagoGasto::EfectivoCaja, array $extra = []) {
        $g = E::gasto($this->solicitante, $this->sucursal, $subtotal, $iva, medio: $medio, extra: $extra);
        $this->servicio->solicitar($g, $this->solicitante);
        $this->servicio->autorizar($g, $this->gerente);

        return $g->fresh();
    };
});

it('paga en efectivo: egreso autorizado en la caja propia del cajero con el gerente como supervisor', function () {
    $gasto = ($this->autorizado)();
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);

    $mov = MovimientoCaja::query()->findOrFail($pagado->movimiento_caja_id);
    expect($pagado->estado)->toBe(EstadoGasto::Pagado)
        ->and($pagado->sesion_caja_id)->toBe($this->sesion->id)
        ->and($pagado->caja_id)->toBe($this->caja->id)
        ->and($mov->tipo)->toBe(TipoMovimientoCaja::EgresoAutorizado)
        ->and((string) $mov->monto)->toBe('1160.00')
        ->and($mov->origen_tipo)->toBe('gasto')
        ->and($mov->origen_uuid)->toBe($gasto->uuid)
        ->and($mov->autorizado_por)->toBe($this->gerente->id)
        ->and((string) app(ServicioCaja::class)->saldos($this->sesion->fresh())->efectivo)->toBe('840.00'); // 2000 - 1160

    expect($this->autorizador->permisosVerificados())->toContain('caja.efectivo.operar')->toContain('gastos.gasto.pagar');
});

it('contabiliza balanceado con IVA: reconocimiento contra acreedor y salida de caja contra acreedor', function () {
    $gasto = ($this->autorizado)();
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);
    $mov = MovimientoCaja::query()->findOrFail($pagado->movimiento_caja_id);

    // Esperado a mano: 5.3.01 cargo 1000.00; 1.5.03 cargo 160.00; 2.3.05 abono 1160.00.
    expect(E::partidas('gastos.gasto_reconocido', $gasto->uuid))->toBe([
        '1.5.03' => ['cargo' => '160.00', 'abono' => '0.00'],
        '2.3.05' => ['cargo' => '0.00', 'abono' => '1160.00'],
        '5.3.01' => ['cargo' => '1000.00', 'abono' => '0.00'],
    ]);
    // Caja: 2.3.05 cargo 1160.00 / 1.1.01 abono 1160.00 → el acreedor puente queda en cero.
    expect(E::partidas('caja.egreso_autorizado', $mov->uuid))->toBe([
        '1.1.01' => ['cargo' => '0.00', 'abono' => '1160.00'],
        '2.3.05' => ['cargo' => '1160.00', 'abono' => '0.00'],
    ]);
});

it('prorratea IVA cuando el empleado absorbe parte del gasto', function () {
    // total 1160.00, empleado 290.00 → empresa 870.00 = 75 %; subtotal 750.00, IVA 120.00.
    $gasto = ($this->autorizado)(extra: ['monto_empleado' => '290.00']);
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);

    expect((string) MovimientoCaja::query()->findOrFail($pagado->movimiento_caja_id)->monto)->toBe('870.00')
        ->and(E::partidas('gastos.gasto_reconocido', $gasto->uuid))->toBe([
            '1.5.03' => ['cargo' => '120.00', 'abono' => '0.00'],
            '2.3.05' => ['cargo' => '0.00', 'abono' => '870.00'],
            '5.3.01' => ['cargo' => '750.00', 'abono' => '0.00'],
        ]);
});

it('falla si el cajero no tiene caja.efectivo.operar, si no tiene caja o si la sesión no está abierta', function () {
    $gasto = ($this->autorizado)();

    $this->autorizador->denegadosPorUsuario[$this->cajero->id] = ['caja.efectivo.operar'];
    expect(fn () => $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto))->toThrow(AuthorizationException::class, 'caja.efectivo.operar');
    $this->autorizador->denegadosPorUsuario = [];

    expect(fn () => $this->servicio->pagar($gasto, User::factory()->create(), new DatosPagoGasto))->toThrow(ErrorGasto::class);

    C::cerrar($this->sesion, $this->cajero, '2000.00', $this->gerente);
    try {
        $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);
        $this->fail('Debió fallar con la caja cerrada');
    } catch (ErrorGasto|ErrorCaja $e) {
        expect($e->getMessage())->not->toBe('');
    }
    expect($gasto->fresh()->estado)->toBe(EstadoGasto::Autorizado)
        ->and(MovimientoCaja::query()->where('origen_uuid', $gasto->uuid)->exists())->toBeFalse();
});

it('no permite que quien autorizó y quien paga en efectivo sean la misma persona', function () {
    $gasto = ($this->autorizado)();
    C::cerrar($this->sesion, $this->cajero, '2000.00', $this->gerente);
    C::abrir($this->caja, $this->gerente, '2000.00', User::factory()->create());

    expect(fn () => $this->servicio->pagar($gasto, $this->gerente, new DatosPagoGasto))->toThrow(Throwable::class);
    expect($gasto->fresh()->estado)->toBe(EstadoGasto::Autorizado);
});

it('es idempotente por gasto: un segundo pago no duplica el movimiento', function () {
    $gasto = ($this->autorizado)();
    $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);

    expect(fn () => $this->servicio->pagar($gasto->fresh(), $this->cajero, new DatosPagoGasto))->toThrow(ErrorGasto::class);
    expect(MovimientoCaja::query()->where('origen_uuid', $gasto->uuid)->count())->toBe(1);
});

it('paga por banco: póliza de egreso acreedor/banco y el gasto aparece como candidato de conciliación', function () {
    $cuenta = E::cuentaBancaria();
    $gasto = ($this->autorizado)('500.00', '80.00', MedioPagoGasto::Transferencia, ['cuenta_bancaria' => $cuenta->id]);
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto(referencia: 'SPEI-998877', fechaPago: '2026-12-10'));

    expect($pagado->estado)->toBe(EstadoGasto::Pagado)
        ->and($pagado->movimiento_caja_id)->toBeNull()
        ->and($pagado->fecha_pago->toDateString())->toBe('2026-12-10');
    $banco = E::partidas('gastos.gasto_pagado_banco', $gasto->uuid);
    expect($banco['2.3.05'])->toBe(['cargo' => '580.00', 'abono' => '0.00'])
        ->and($banco)->toHaveCount(2)
        ->and(collect($banco)->except('2.3.05')->first())->toBe(['cargo' => '0.00', 'abono' => '580.00']);

    $fuente = app(FuenteGastosConciliables::class);
    $candidatas = collect($fuente->candidatas($cuenta->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31')))->values()->all();
    expect($candidatas)->toHaveCount(1)
        ->and($candidatas[0]->uuid)->toBe($gasto->uuid)
        ->and($candidatas[0]->sentido)->toBe(SentidoMovimiento::Cargo)
        ->and((string) $candidatas[0]->monto)->toBe('580.00')
        ->and($fuente->buscar('gasto', $gasto->uuid)?->referencia)->toBe('SPEI-998877');
});

it('reversa un pago en efectivo con la sesión abierta: contramovimiento y contra-asientos', function () {
    $gasto = ($this->autorizado)();
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);
    $mov = MovimientoCaja::query()->findOrFail($pagado->movimiento_caja_id);

    $reversado = $this->servicio->reversar($pagado, $this->gerente, 'Pago duplicado con proveedor');

    expect($reversado->estado)->toBe(EstadoGasto::Reversado)
        ->and($reversado->motivo_cierre)->toBe('Pago duplicado con proveedor')
        ->and((string) app(ServicioCaja::class)->saldos($this->sesion->fresh())->efectivo)->toBe('2000.00')
        ->and(E::reversada('caja.egreso_autorizado', $mov->uuid))->toBeTrue()
        ->and(E::reversada('gastos.gasto_reconocido', $gasto->uuid))->toBeTrue();
    expect(fn () => $this->servicio->reversar($reversado, $this->gerente, 'otra vez'))->toThrow(ErrorGasto::class);
});

it('reversa un pago en efectivo de sesión cerrada con reintegro en la caja abierta de quien reversa', function () {
    $gasto = ($this->autorizado)();
    $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);
    C::cerrar($this->sesion, $this->cajero, '840.00', $this->gerente);
    $nueva = C::abrir($this->caja, $this->cajero, '2000.00', User::factory()->create());

    $this->servicio->reversar($gasto->fresh(), $this->cajero, 'Proveedor devolvió el efectivo');

    $reintegro = MovimientoCaja::query()->where('origen_tipo', 'gasto_reintegro')->where('origen_uuid', $gasto->uuid)->sole();
    expect($reintegro->sesion_id)->toBe($nueva->id)
        ->and($reintegro->tipo)->toBe(TipoMovimientoCaja::IngresoOtro)
        ->and((string) $reintegro->monto)->toBe('1160.00')
        ->and($gasto->fresh()->estado)->toBe(EstadoGasto::Reversado);
});

it('reconoce el gasto al comprobar cuando la empresa configura el momento contable en comprobación', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'gastos.momento_contable', TipoConfiguracion::Texto, 'comprobacion');
    E::categoria('combustible')->forceFill(['requiere_comprobante' => false])->save();
    $gasto = ($this->autorizado)();
    $pagado = $this->servicio->pagar($gasto, $this->cajero, new DatosPagoGasto);
    expect($pagado->poliza_reconocimiento_id)->toBeNull();

    $comprobado = $this->servicio->comprobar($pagado, $this->solicitante);
    expect($comprobado->estado)->toBe(EstadoGasto::Comprobado)
        ->and($comprobado->poliza_reconocimiento_id)->not->toBeNull()
        ->and(E::partidas('gastos.gasto_reconocido', $gasto->uuid)['5.3.01']['cargo'])->toBe('1000.00');
});
