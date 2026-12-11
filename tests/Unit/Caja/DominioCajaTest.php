<?php

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\TipoDiferencia;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Models\User;

/* Pruebas puras (sin base de datos). */

function cajaUsuarioEnMemoria(): User
{
    $usuario = new User;
    $usuario->id = 7;

    return $usuario;
}

it('suma el conteo por denominación con exactitud decimal', function () {
    $conteo = ConteoEfectivo::desdeArreglo([
        ['tipo' => 'billete', 'valor' => '500', 'cantidad' => 3],
        ['tipo' => 'moneda', 'valor' => '0.50', 'cantidad' => '7'],
        ['tipo' => 'moneda', 'valor' => '0.10', 'cantidad' => 3],
        ['tipo' => 'billete', 'valor' => '20', 'cantidad' => 0],
    ]);

    expect((string) $conteo->total())->toBe('1503.80')
        ->and((string) ConteoEfectivo::vacio()->total())->toBe('0.00');
});

it('rechaza conteos inválidos', function (array $renglon) {
    ConteoEfectivo::desdeArreglo([$renglon]);
})->throws(InvalidArgumentException::class)->with([
    'float en valor' => [['tipo' => 'billete', 'valor' => 500.0, 'cantidad' => 1]],
    'tres decimales' => [['tipo' => 'moneda', 'valor' => '0.505', 'cantidad' => 1]],
    'cantidad negativa' => [['tipo' => 'billete', 'valor' => '100', 'cantidad' => -1]],
    'cantidad decimal' => [['tipo' => 'billete', 'valor' => '100', 'cantidad' => '1.5']],
    'tipo desconocido' => [['tipo' => 'cheque', 'valor' => '100', 'cantidad' => 1]],
]);

it('rechaza denominaciones repetidas en el conteo', function () {
    ConteoEfectivo::desdeArreglo([
        ['tipo' => 'billete', 'valor' => '100', 'cantidad' => 1],
        ['tipo' => 'billete', 'valor' => '100.00', 'cantidad' => 2],
    ]);
})->throws(InvalidArgumentException::class, 'repetida');

it('define la máquina de estados de la sesión explícitamente', function () {
    expect(EstadoSesionCaja::Abierta->puedeCambiarA(EstadoSesionCaja::EnCorte))->toBeTrue()
        ->and(EstadoSesionCaja::Abierta->puedeCambiarA(EstadoSesionCaja::Cancelada))->toBeTrue()
        ->and(EstadoSesionCaja::Abierta->puedeCambiarA(EstadoSesionCaja::Cerrada))->toBeFalse()
        ->and(EstadoSesionCaja::EnCorte->puedeCambiarA(EstadoSesionCaja::Cerrada))->toBeTrue()
        ->and(EstadoSesionCaja::EnCorte->puedeCambiarA(EstadoSesionCaja::Abierta))->toBeTrue()
        ->and(EstadoSesionCaja::Cerrada->transicionesPermitidas())->toBe([])
        ->and(EstadoSesionCaja::Cancelada->transicionesPermitidas())->toBe([])
        ->and(EstadoSesionCaja::EnCorte->esViva())->toBeTrue()
        ->and(EstadoSesionCaja::Cerrada->esViva())->toBeFalse();
});

it('mapea cada tipo de movimiento a su naturaleza y responsabilidad contable', function () {
    expect(TipoMovimientoCaja::IngresoPago->naturaleza())->toBe(NaturalezaMovimiento::Entrada)
        ->and(TipoMovimientoCaja::DesembolsoEfectivo->naturaleza())->toBe(NaturalezaMovimiento::Salida)
        ->and(TipoMovimientoCaja::Reverso->naturaleza())->toBeNull()
        ->and(TipoMovimientoCaja::IngresoPago->eventoContable())->toBeNull()         // lo contabiliza Pagos
        ->and(TipoMovimientoCaja::DesembolsoEfectivo->eventoContable())->toBeNull()  // lo contabiliza Desembolsos
        ->and(TipoMovimientoCaja::FondeoEntrada->eventoContable())->toBeNull()       // lo contabiliza Tesorería
        ->and(TipoMovimientoCaja::FondoInicial->eventoContable())->toBeNull()
        ->and(TipoMovimientoCaja::IngresoOtro->eventoContable())->toBe('caja.ingreso_otro')
        ->and(TipoMovimientoCaja::EgresoAutorizado->eventoContable())->toBe('caja.egreso_autorizado')
        ->and(TipoMovimientoCaja::RetiroAutorizado->eventoContable())->toBe('caja.egreso_autorizado')
        ->and(TipoMovimientoCaja::DepositoBancario->eventoContable())->toBe('caja.deposito_bancario')
        ->and(TipoMovimientoCaja::EgresoAutorizado->requiereAutorizacion())->toBeTrue()
        ->and(TipoMovimientoCaja::IngresoPago->requiereAutorizacion())->toBeFalse()
        ->and(TipoMovimientoCaja::registrablesExternamente())->not->toContain(TipoMovimientoCaja::AjusteFaltante, TipoMovimientoCaja::Reverso, TipoMovimientoCaja::FondoInicial)
        ->and(TipoDiferencia::Faltante->tipoMovimiento())->toBe(TipoMovimientoCaja::AjusteFaltante)
        ->and(MedioCaja::Efectivo->esEfectivo())->toBeTrue()
        ->and(MedioCaja::Tarjeta->esEfectivo())->toBeFalse();
});

it('el contrato público RegistroMovimientoCaja rechaza float y normaliza a 2 decimales', function () {
    $nuevo = fn (mixed $monto, array $extra = []) => new RegistroMovimientoCaja(
        '0190a1b2-0000-7000-8000-000000000001', TipoMovimientoCaja::IngresoPago, $monto, MedioCaja::Efectivo, cajaUsuarioEnMemoria(),
        ...($extra + ['origenTipo' => 'pago', 'origenUuid' => '0190a1b2-0000-7000-8000-000000000002']),
    );

    expect((string) $nuevo('125')->monto)->toBe('125.00')
        ->and((string) $nuevo(125)->monto)->toBe('125.00')
        ->and((string) $nuevo('0.1')->monto)->toBe('0.10')
        ->and(fn () => $nuevo(0.1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $nuevo('1.001'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $nuevo('-1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $nuevo('10', ['origenUuid' => 'no-es-uuid']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $nuevo('10', ['origenTipo' => null]))->toThrow(InvalidArgumentException::class);
});
