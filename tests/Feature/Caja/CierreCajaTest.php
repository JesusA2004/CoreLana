<?php

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioDiferenciasCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '2000.00']);
    $this->cajero = User::factory()->create();
    $this->supervisor = User::factory()->create();
    $this->sesion = E::abrir($this->caja, $this->cajero, '2000.00');
});

/** Centavos enteros → cadena decimal (sin floats). */
function cajaCentavos(int $centavos): string
{
    return intdiv($centavos, 100).'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * @return array<string, string> cuenta => [cargo, abono] de la póliza
 */
function cajaPartidas(Poliza $poliza): array
{
    $resultado = [];
    foreach (PartidaContable::query()->where('poliza_id', $poliza->id)->get() as $p) {
        $codigo = CuentaContable::query()->whereKey($p->cuenta_id)->value('codigo');
        $resultado[$codigo] = (string) $p->cargo.'|'.(string) $p->abono.'|'.$p->tercero_tipo;
    }
    ksort($resultado);

    return $resultado;
}

it('calcula el esperado del cierre exactamente igual a un cálculo independiente de 200 movimientos aleatorios', function () {
    mt_srand(20261211);
    // Esperado calculado en la prueba con enteros (centavos), independiente del servicio.
    $efectivo = 200000;
    $porMedio = ['efectivo' => ['e' => 200000, 's' => 0], 'tarjeta' => ['e' => 0, 's' => 0], 'transferencia' => ['e' => 0, 's' => 0]];

    for ($i = 0; $i < 200; $i++) {
        $monto = mt_rand(1, 25000) * 10; // múltiplos de $0.10: el efectivo final debe poder contarse en piezas MXN
        $opcion = mt_rand(1, 6);
        [$tipo, $medio, $extra] = match ($opcion) {
            1, 2 => [TipoMovimientoCaja::IngresoPago, MedioCaja::Efectivo, []],
            3 => [TipoMovimientoCaja::IngresoPago, mt_rand(0, 1) ? MedioCaja::Tarjeta : MedioCaja::Transferencia, []],
            4 => [TipoMovimientoCaja::IngresoOtro, MedioCaja::Efectivo, ['cuentaContrapartida' => '4.3.02']],
            5 => [TipoMovimientoCaja::DesembolsoEfectivo, MedioCaja::Efectivo, []],
            default => [TipoMovimientoCaja::EgresoAutorizado, MedioCaja::Efectivo, ['autorizadoPor' => $this->supervisor, 'cuentaContrapartida' => '5.3.01']],
        };
        $salida = $tipo->naturaleza()?->value === 'salida';
        if ($salida && $monto > $efectivo) {
            $monto = max(10, intdiv($efectivo, 20) * 10);
            if ($monto > $efectivo) {
                continue;
            }
        }

        E::movimiento($this->sesion, $this->cajero, $tipo, cajaCentavos($monto), $medio, $extra);
        $porMedio[$medio->value][$salida ? 's' : 'e'] += $monto;
        if ($medio === MedioCaja::Efectivo) {
            $efectivo += $salida ? -$monto : $monto;
        }
    }

    $esperado = cajaCentavos($efectivo);
    expect((string) app(ServicioCaja::class)->saldoEfectivo($this->sesion))->toBe($esperado);

    $corte = E::cerrar($this->sesion, $this->cajero, $esperado);
    $sesion = $this->sesion->fresh();

    expect((string) $corte->efectivo_esperado)->toBe($esperado)
        ->and((string) $corte->diferencia)->toBe('0.00')
        ->and((string) $sesion->efectivo_esperado_cierre)->toBe($esperado)
        ->and($sesion->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and($corte->totales['por_medio']['efectivo']['entradas'])->toBe(cajaCentavos($porMedio['efectivo']['e']))
        ->and($corte->totales['por_medio']['efectivo']['salidas'])->toBe(cajaCentavos($porMedio['efectivo']['s']))
        ->and($corte->totales['por_medio']['tarjeta']['entradas'] ?? '0.00')->toBe(cajaCentavos($porMedio['tarjeta']['e']))
        ->and(DiferenciaCaja::query()->count())->toBe(0);
});

it('cierra una sola vez (segundo cierre 409 sesion_ya_cerrada) y rechaza movimientos posteriores al cierre', function () {
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '100.00');
    E::cerrar($this->sesion, $this->cajero, '2100.00');

    try {
        E::cerrar($this->sesion, $this->cajero, '2100.00');
        $this->fail('Se esperaba sesion_ya_cerrada');
    } catch (ErrorCaja $e) {
        expect($e->codigo)->toBe('caja.sesion_ya_cerrada')->and($e->estado)->toBe(409);
    }

    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and((string) $this->sesion->fresh()->efectivo_final_cierre)->toBe('0.00')
        ->and(CorteCaja::query()->where('sesion_id', $this->sesion->id)->where('tipo', 'final')->count())->toBe(1)
        ->and(ComprobanteCaja::query()->where('sesion_id', $this->sesion->id)->where('tipo', 'cierre')->count())->toBe(1);

    expect(fn () => E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoOtro, '1.00', extra: ['cuentaContrapartida' => '4.3.02']))
        ->toThrow(ErrorCaja::class, 'no admite movimientos');
    // ADR 0006: un cobro posterior no se rechaza; entra a la sesión de continuidad.
    expect(E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '1.00')->sesion_id)->not->toBe($this->sesion->id);
});

it('faltante sobre tolerancia: exige supervisor al cerrar y su flujo respeta la segregación hasta contabilizar', function () {
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '500.00');

    expect(fn () => E::cerrar($this->sesion, $this->cajero, '2450.00'))->toThrow(ErrorCaja::class, 'supervisor')
        ->and(fn () => E::cerrar($this->sesion, $this->cajero, '2450.00', $this->cajero))->toThrow(ErrorCaja::class, 'Nadie puede autorizar');
    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Abierta);

    $corte = E::cerrar($this->sesion, $this->cajero, '2450.00', $this->supervisor);
    $sesion = $this->sesion->fresh();
    $diferencia = DiferenciaCaja::query()->where('sesion_id', $sesion->id)->sole();

    expect((string) $sesion->diferencia_cierre)->toBe('-50.00')
        ->and($sesion->cierre_autorizado_por)->toBe($this->supervisor->id)
        ->and((string) $corte->totales['efectivo_final'])->toBe('2450.00')
        ->and($diferencia->tipo->value)->toBe('faltante')
        ->and((string) $diferencia->monto)->toBe('50.00');

    $servicio = app(ServicioDiferenciasCaja::class);
    expect(fn () => $servicio->autorizar($diferencia->uuid, $this->supervisor))->toThrow(ErrorCaja::class, 'justificarse');

    $servicio->justificar($diferencia->uuid, $this->cajero, 'Error al dar cambio a un cliente.');
    expect(fn () => $servicio->autorizar($diferencia->uuid, $this->cajero))->toThrow(ErrorCaja::class, 'no puede autorizarla');

    $this->autorizador->limites[Permisos::DIFERENCIA_AUTORIZAR] = '10.00';
    expect(fn () => $servicio->autorizar($diferencia->uuid, $this->supervisor))->toThrow(AuthorizationException::class);
    $this->autorizador->limites = [];

    $resultado = $servicio->autorizar($diferencia->uuid, $this->supervisor, 'Se descuenta en nómina');
    $poliza = Poliza::query()->findOrFail($resultado->poliza_id);

    expect($resultado->estado)->toBe(EstadoDiferenciaCaja::Contabilizada)
        ->and($poliza->evento_tipo)->toBe('caja.diferencia')
        ->and($poliza->estado->value)->toBe('contabilizada')
        ->and(cajaPartidas($poliza))->toBe([
            '1.1.01' => '0.00|50.00|caja',
            '1.5.01' => '50.00|0.00|colaborador',
        ]);

    // Idempotente: autorizar de nuevo no genera otra póliza.
    expect($servicio->autorizar($diferencia->uuid, $this->supervisor)->poliza_id)->toBe($poliza->id)
        ->and(Poliza::query()->where('evento_tipo', 'caja.diferencia')->count())->toBe(1);
});

it('sobrante dentro de tolerancia cierra sin supervisor y se contabiliza contra sobrantes de caja', function () {
    $this->caja->forceFill(['tolerancia_diferencia' => '25.00'])->save();

    E::cerrar($this->sesion, $this->cajero, '2020.00');
    $diferencia = DiferenciaCaja::query()->where('sesion_id', $this->sesion->id)->sole();
    expect($diferencia->tipo->value)->toBe('sobrante')
        ->and($this->sesion->fresh()->cierre_autorizado_por)->toBeNull();

    $servicio = app(ServicioDiferenciasCaja::class);
    $servicio->justificar($diferencia->uuid, $this->cajero, 'Cliente no recogió su cambio.');
    $poliza = Poliza::query()->findOrFail($servicio->autorizar($diferencia->uuid, $this->supervisor)->poliza_id);

    expect(cajaPartidas($poliza))->toBe([
        '1.1.01' => '20.00|0.00|caja',
        '2.3.02' => '0.00|20.00|',
    ]);
});

it('registra arqueos parciales, cortes parciales y la diferencia de un arqueo una sola vez', function () {
    $sesiones = app(ServicioSesionesCaja::class);
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '300.00');
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '120.00', MedioCaja::Tarjeta);

    $arqueo = $sesiones->arquear($this->sesion->uuid, $this->cajero, E::conteoDe('2290.00'), $this->supervisor, 'Arqueo sorpresa');
    expect((string) $arqueo->efectivo_esperado)->toBe('2300.00')
        ->and((string) $arqueo->diferencia)->toBe('-10.00')
        ->and($arqueo->supervisor_id)->toBe($this->supervisor->id)
        // El arqueo es informativo: el saldo no cambia hasta registrar la diferencia.
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesion))->toBe('2300.00');

    expect(fn () => $sesiones->arquear($this->sesion->uuid, $this->cajero, E::conteoDe('1.00'), $this->cajero))
        ->toThrow(ErrorCaja::class, 'propio arqueo');

    $diferencias = app(ServicioDiferenciasCaja::class);
    $d = $diferencias->registrarDesdeArqueo($arqueo->uuid, $this->cajero);
    expect((string) app(ServicioCaja::class)->saldoEfectivo($this->sesion))->toBe('2290.00')
        ->and(fn () => $diferencias->registrarDesdeArqueo($arqueo->uuid, $this->cajero))->toThrow(ErrorCaja::class, 'ya fue registrada');

    $corte1 = $sesiones->cortarParcial($this->sesion->uuid, $this->cajero);
    $corte2 = $sesiones->cortarParcial($this->sesion->uuid, $this->cajero, E::conteoDe('2290.00'));
    expect($corte1->numero)->toBe(1)
        ->and($corte2->numero)->toBe(2)
        ->and((string) $corte2->diferencia)->toBe('0.00')
        ->and($corte1->totales['por_medio']['tarjeta']['entradas'])->toBe('120.00')
        ->and($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Abierta)
        ->and($d->origen->value)->toBe('arqueo');

    $final = E::cerrar($this->sesion, $this->cajero, '2290.00');
    expect($final->numero)->toBe(3)->and($final->tipo->value)->toBe('final');
});

it('pertenece a la empresa en contexto: otra empresa no ve sesiones ni movimientos', function () {
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '10.00');
    $otra = E::empresa();

    expect(SesionCaja::query()->count())->toBe(0)
        ->and(MovimientoCaja::query()->count())->toBe(0)
        ->and(fn () => app(ServicioCaja::class)->bloquearSesion($this->sesion->uuid))->toThrow(ErrorCaja::class)
        ->and($otra->id)->not->toBe($this->empresa->id);

    expect(fn () => E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '1.00', extra: ['origenUuid' => (string) Str::uuid7(), 'origenTipo' => 'pago']))
        ->toThrow(ErrorCaja::class, 'no encontrada');
});
