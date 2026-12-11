<?php

use App\Dominios\Caja\Enums\EstadoTransferenciaCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioTransferenciasCaja;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Models\User;
use Brick\Math\BigDecimal;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->origen = E::caja(['fondo_fijo' => '5000.00', 'tipo' => TipoCaja::Tesoreria]);
    $this->destino = E::caja(['cuenta_contable_efectivo' => '1.1.01']);
    $this->tesorero = User::factory()->create();
    $this->cajero = User::factory()->create();
    $this->sesionOrigen = E::abrir($this->origen, $this->tesorero, '5000.00');
    $this->sesionDestino = E::abrir($this->destino, $this->cajero);
    $this->servicio = app(ServicioTransferenciasCaja::class);
    $this->saldo = fn ($sesion) => (string) app(ServicioCaja::class)->saldoEfectivo($sesion);
});

it('transfiere en dos fases: el efectivo queda en tránsito hasta recibirse y se contabiliza al recibir', function () {
    $t = $this->servicio->enviar($this->sesionOrigen->uuid, $this->destino->uuid, BigDecimal::of('1200.00'), $this->tesorero, 'Dotación');

    expect($t->estado)->toBe(EstadoTransferenciaCaja::Enviada)
        ->and(($this->saldo)($this->sesionOrigen))->toBe('3800.00')
        ->and(($this->saldo)($this->sesionDestino))->toBe('0.00')
        ->and(TransferenciaCaja::query()->where('estado', 'enviada')->count())->toBe(1)
        ->and(Poliza::query()->where('evento_tipo', 'caja.transferencia')->count())->toBe(0);

    $recibida = $this->servicio->recibir($t->uuid, $this->cajero);
    $otra = $this->servicio->recibir($t->uuid, $this->cajero); // idempotente

    expect($recibida->estado)->toBe(EstadoTransferenciaCaja::Recibida)
        ->and($otra->movimiento_entrada_id)->toBe($recibida->movimiento_entrada_id)
        ->and(($this->saldo)($this->sesionDestino))->toBe('1200.00')
        ->and(MovimientoCaja::query()->where('origen_uuid', $t->uuid)->pluck('tipo')->map->value->sort()->values()->all())
        ->toBe(['transferencia_entrada', 'transferencia_salida'])
        ->and(ComprobanteCaja::query()->where('documento_tipo', 'transferencia_caja')->count())->toBe(2);

    $poliza = Poliza::query()->where('evento_tipo', 'caja.transferencia')->sole();
    $partidas = PartidaContable::query()->where('poliza_id', $poliza->id)->orderBy('id')->get();
    expect($partidas)->toHaveCount(2)
        ->and((string) $partidas->firstWhere('tercero_id', $this->destino->id)->cargo)->toBe('1200.00')
        ->and((string) $partidas->firstWhere('tercero_id', $this->origen->id)->abono)->toBe('1200.00');

    expect(fn () => $this->servicio->rechazar($t->uuid, $this->cajero, 'Ya no procede'))->toThrow(ErrorCaja::class, 'tránsito');
});

it('al rechazar devuelve el efectivo a la caja origen sin tocar el movimiento original', function () {
    $t = $this->servicio->enviar($this->sesionOrigen->uuid, $this->destino->uuid, BigDecimal::of('700.00'), $this->tesorero);
    $salida = MovimientoCaja::query()->findOrFail($t->movimiento_salida_id);

    $rechazada = $this->servicio->rechazar($t->uuid, $this->cajero, 'Monto no solicitado');
    $this->servicio->rechazar($t->uuid, $this->cajero, 'Monto no solicitado'); // idempotente

    $devolucion = MovimientoCaja::query()->findOrFail($rechazada->movimiento_devolucion_id);
    expect($rechazada->estado)->toBe(EstadoTransferenciaCaja::Rechazada)
        ->and($devolucion->tipo)->toBe(TipoMovimientoCaja::Reverso)
        ->and($devolucion->movimiento_revertido_id)->toBe($salida->id)
        ->and((string) $salida->fresh()->monto)->toBe('700.00')
        ->and(($this->saldo)($this->sesionOrigen))->toBe('5000.00')
        ->and(($this->saldo)($this->sesionDestino))->toBe('0.00')
        ->and(Poliza::query()->where('evento_tipo', 'caja.transferencia')->count())->toBe(0);

    expect(fn () => $this->servicio->recibir($t->uuid, $this->cajero))->toThrow(ErrorCaja::class, 'tránsito');
});

it('valida efectivo suficiente, caja distinta y sesión abierta en destino', function () {
    expect(fn () => $this->servicio->enviar($this->sesionOrigen->uuid, $this->destino->uuid, BigDecimal::of('5000.01'), $this->tesorero))
        ->toThrow(ErrorCaja::class, 'Efectivo insuficiente')
        ->and(fn () => $this->servicio->enviar($this->sesionOrigen->uuid, $this->origen->uuid, BigDecimal::of('1.00'), $this->tesorero))
        ->toThrow(ErrorCaja::class, 'distinta');

    $t = $this->servicio->enviar($this->sesionOrigen->uuid, $this->destino->uuid, BigDecimal::of('100.00'), $this->tesorero);
    E::cerrar($this->sesionDestino, $this->cajero, '0.00');

    expect(fn () => $this->servicio->recibir($t->uuid, $this->cajero))->toThrow(ErrorCaja::class, 'no tiene una sesión abierta');

    // Se recibe en la siguiente sesión de la caja destino.
    $nueva = E::abrir($this->destino, $this->cajero);
    expect($this->servicio->recibir($t->uuid, $this->cajero)->sesion_destino_id)->toBe($nueva->id);
});
