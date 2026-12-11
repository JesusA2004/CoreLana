<?php

use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Enums\EstadoEntregaEfectivo;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioEntregasEfectivo;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * Entrega del efectivo de cierre a la coordinadora (regla de dos personas). Montos esperados a mano:
 * fondo 1,000 + pago 500 = 1,500 contados y entregados; la caja queda en 0.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '1000.00']);
    $this->cajero = User::factory()->create();
    [$this->boveda, $this->coordinadora, $this->sesionBoveda] = E::boveda();
    $this->sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '500.00');
    $this->sesiones = app(ServicioSesionesCaja::class);
    $this->entregas = app(ServicioEntregasEfectivo::class);
    $this->cerrar = fn (?User $coordinadora, string $contado = '1500.00') => $this->sesiones->cerrar($this->sesion->uuid, new DatosCierreSesion($this->cajero, E::conteoDe($contado), coordinadora: $coordinadora));
});

it('no cierra con efectivo sin entrega a una coordinadora', function () {
    expect(fn () => ($this->cerrar)(null))->toThrow(ErrorCaja::class, 'debe entregarse a una coordinadora');
    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Abierta);

    // Y la base de datos tampoco lo permite: cerrada con efectivo y sin entrega recibida.
    $error = E::errorBd(fn () => DB::table('sesiones_caja')->where('id', $this->sesion->id)->update([
        'estado' => 'cerrada', 'cerrada_en' => now(), 'efectivo_contado_cierre' => '1500.00', 'efectivo_esperado_cierre' => '1500.00',
        'diferencia_cierre' => '0', 'efectivo_retenido' => '0', 'efectivo_entregado' => '1500.00', 'efectivo_final_cierre' => '0',
    ]));
    expect($error)->toContain('sesiones_caja');
});

it('rechaza la entrega a uno mismo y a quien no tiene permiso o ámbito para recibir', function () {
    expect(fn () => ($this->cerrar)($this->cajero))->toThrow(ErrorCaja::class, 'a uno mismo');

    $sinPermiso = User::factory()->create();
    $this->autorizador->denegadosPorUsuario[$sinPermiso->id] = [Permisos::ENTREGA_RECIBIR];
    expect(fn () => ($this->cerrar)($sinPermiso))->toThrow(ErrorCaja::class, 'no puede recibir efectivo');
    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Abierta)
        ->and(EntregaEfectivo::query()->count())->toBe(0);

    // CHECK de dos personas en la base.
    ($this->cerrar)($this->coordinadora);
    $entrega = E::entregaPendiente($this->sesion);
    $error = E::errorBd(fn () => DB::table('entregas_efectivo')->where('id', $entrega->id)->update(['recibido_por' => $this->cajero->id]));
    expect($error)->toContain('entregas_efectivo');
});

it('recepción que coincide: cierra con efectivo final 0, mueve el efectivo a la bóveda y contabiliza cuadrado', function () {
    $corte = ($this->cerrar)($this->coordinadora);
    $sesion = $this->sesion->fresh();
    expect($sesion->estado)->toBe(EstadoSesionCaja::PendienteEntrega)
        ->and($corte->totales['efectivo_a_entregar'])->toBe('1500.00');

    // Pendiente de entrega: no admite operaciones ni puede abrirse otra sesión en la caja.
    expect(fn () => E::movimiento($sesion, $this->cajero, TipoMovimientoCaja::IngresoOtro, '1.00', extra: ['cuentaContrapartida' => '4.3.02']))->toThrow(ErrorCaja::class);
    expect(fn () => E::abrir($this->caja, $this->cajero))->toThrow(ErrorCaja::class, 'pendiente de entrega');

    $entrega = $this->entregas->recibir(E::entregaPendiente($sesion)->uuid, $this->coordinadora, E::conteoDe('1500.00'));
    $sesion->refresh();

    expect($entrega->estado)->toBe(EstadoEntregaEfectivo::Recibida)
        ->and((string) $entrega->monto_recibido)->toBe('1500.00')
        ->and($entrega->caja_resguardo_id)->toBe($this->boveda->id)
        ->and($sesion->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and((string) $sesion->efectivo_final_cierre)->toBe('0.00')
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($sesion))->toBe('0.00')
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesionBoveda))->toBe('1500.00')
        ->and($this->caja->fresh()->ultimo_evento_ciclo)->toBe('cierre')
        ->and(MovimientoCaja::query()->where('origen_uuid', $entrega->uuid)->pluck('tipo')->map(fn ($t) => $t->value)->sort()->values()->all())
        ->toBe(['entrega_entrada', 'entrega_salida']);

    $poliza = Poliza::query()->where('evento_tipo', 'caja.entrega_efectivo')->where('evento_uuid', $entrega->uuid)->sole();
    $partidas = PartidaContable::query()->where('poliza_id', $poliza->id)->get();
    expect((string) Decimal::sumar($partidas->map(fn ($p) => (string) $p->cargo)))->toBe('1500.00')
        ->and((string) Decimal::sumar($partidas->map(fn ($p) => (string) $p->abono)))->toBe('1500.00');

    expect(DB::table('eventos_outbox')->whereIn('tipo', ['caja.entrega_registrada', 'caja.entrega_recibida', 'caja.efectivo_resguardado', 'caja.sesion_cerrada'])->pluck('tipo')->unique()->count())->toBe(4);

    // Inmutable una vez recibida.
    $error = E::errorBd(fn () => DB::table('entregas_efectivo')->where('id', $entrega->id)->update(['monto_recibido' => '1.00']));
    expect($error)->toContain('inmutable');

    // La siguiente apertura espera 0 (todo se entregó).
    expect((string) $this->sesiones->fondoEsperado($this->caja->fresh()))->toBe('0.00');
});

it('un conteo distinto en la recepción genera la diferencia (faltante) a cargo del cajero', function () {
    ($this->cerrar)($this->coordinadora);
    $entrega = $this->entregas->recibir(E::entregaPendiente($this->sesion)->uuid, $this->coordinadora, E::conteoDe('1480.00'));

    $diferencia = DiferenciaCaja::query()->whereKey($entrega->diferencia_id)->sole();
    expect((string) $entrega->diferencia_recepcion)->toBe('-20.00')
        ->and($diferencia->tipo->value)->toBe('faltante')
        ->and((string) $diferencia->monto)->toBe('20.00')
        ->and($diferencia->origen->value)->toBe('entrega')
        ->and($diferencia->sesion_id)->toBe($this->sesion->id)
        ->and($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesion))->toBe('0.00')
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesionBoveda))->toBe('1480.00');
});

it('una entrega rechazada mantiene la sesión sin cerrar hasta registrar una nueva', function () {
    ($this->cerrar)($this->coordinadora);
    $primera = E::entregaPendiente($this->sesion);
    $otra = User::factory()->create();
    expect(fn () => $this->entregas->recibir($primera->uuid, $otra, E::conteoDe('1500.00')))->toThrow(ErrorCaja::class, 'destinataria');

    $rechazada = $this->entregas->rechazar($primera->uuid, $this->coordinadora, 'Faltan billetes de 500');
    expect($rechazada->estado)->toBe(EstadoEntregaEfectivo::Rechazada)
        ->and($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::PendienteEntrega)
        ->and(fn () => $this->entregas->recibir($primera->uuid, $this->coordinadora, E::conteoDe('1500.00')))->toThrow(ErrorCaja::class, 'rechazada');

    $nueva = $this->entregas->registrar($this->sesion->uuid, $this->cajero, $this->coordinadora);
    expect(fn () => $this->entregas->registrar($this->sesion->uuid, $this->cajero, $this->coordinadora))->toThrow(ErrorCaja::class, 'entrega vigente');
    $this->entregas->recibir($nueva->uuid, $this->coordinadora, E::conteoDe('1500.00'));
    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and(EntregaEfectivo::query()->where('sesion_id', $this->sesion->id)->pluck('estado')->map(fn ($e) => $e->value)->all())->toBe(['rechazada', 'recibida']);
});

it('la doble recepción es idempotente y la segregación se valida con el Autorizador', function () {
    ($this->cerrar)($this->coordinadora);
    $uuid = E::entregaPendiente($this->sesion)->uuid;
    $a = $this->entregas->recibir($uuid, $this->coordinadora, E::conteoDe('1500.00'));
    $b = $this->entregas->recibir($uuid, $this->coordinadora, E::conteoDe('1500.00'));

    expect($b->id)->toBe($a->id)
        ->and(MovimientoCaja::query()->where('origen_uuid', $uuid)->count())->toBe(2)
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesionBoveda))->toBe('1500.00');
    expect($this->autorizador->permisosVerificados())->toContain(Permisos::ENTREGA_RECIBIR);
});

it('coordinadora sin bóveda abierta no puede recibir', function () {
    $sinBoveda = User::factory()->create();
    ($this->cerrar)($sinBoveda);
    expect(fn () => $this->entregas->recibir(E::entregaPendiente($this->sesion)->uuid, $sinBoveda, E::conteoDe('1500.00')))
        ->toThrow(ErrorCaja::class, 'bóveda');
    expect($this->sesion->fresh()->estado)->toBe(EstadoSesionCaja::PendienteEntrega);
});

it('conserva_fondo_fijo: entrega solo el excedente y la caja queda con su fondo fijo', function () {
    $caja = E::caja(['fondo_fijo' => '300.00', 'conserva_fondo_fijo' => true]);
    $cajero = User::factory()->create();
    $sesion = E::abrir($caja, $cajero, '300.00');
    E::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoPago, '700.00');

    expect(fn () => $this->sesiones->cerrar($sesion->uuid, new DatosCierreSesion($cajero, E::conteoDe('1000.00'), coordinadora: $this->coordinadora)))
        ->toThrow(ErrorCaja::class, 'conteo_entrega');
    E::cerrar($sesion, $cajero, '1000.00', null, $this->coordinadora);

    $sesion->refresh();
    $entrega = EntregaEfectivo::query()->where('sesion_id', $sesion->id)->sole();
    expect($sesion->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and((string) $entrega->monto)->toBe('700.00')
        ->and((string) $sesion->efectivo_retenido)->toBe('300.00')
        ->and((string) $sesion->efectivo_final_cierre)->toBe('300.00')
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($sesion))->toBe('300.00')
        ->and((string) $this->sesiones->fondoEsperado($caja->fresh()))->toBe('300.00');
    expect((string) E::abrir($caja, $cajero, '300.00')->fondo_esperado)->toBe('300.00');
});

it('destino del resguardo: depósito bancario desde la bóveda ligado a la entrega', function () {
    E::cerrar($this->sesion, $this->cajero, '1500.00', null, $this->coordinadora);
    $entrega = EntregaEfectivo::query()->where('sesion_id', $this->sesion->id)->sole();
    $cuenta = (string) Str::uuid7(); // cuenta bancaria de Tesorería (referencia)

    $this->autorizador->denegadosPorUsuario[$this->cajero->id] = [Permisos::BOVEDA_DEPOSITAR];
    expect(fn () => $this->entregas->depositar($entrega->uuid, $this->cajero, '1.1.02', $cuenta))->toThrow(AuthorizationException::class);

    $resultado = $this->entregas->depositar($entrega->uuid, $this->coordinadora, '1.1.02', $cuenta);
    $deposito = MovimientoCaja::query()->where('uuid', $resultado->destino_referencia_uuid)->sole();
    expect($resultado->destino->value)->toBe('deposito_bancario')
        ->and($deposito->tipo)->toBe(TipoMovimientoCaja::DepositoBancario)
        ->and($deposito->origen_uuid)->toBe($entrega->uuid)
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($this->sesionBoveda))->toBe('0.00')
        ->and(DB::table('eventos_outbox')->where('tipo', 'caja.efectivo_depositado')->count())->toBe(1);
    expect(fn () => $this->entregas->depositar($entrega->uuid, $this->coordinadora, '1.1.02', $cuenta))->toThrow(ErrorCaja::class, 'resguardo');
});

it('alerta una sola vez las entregas pendientes más de N minutos (comando por empresa)', function () {
    ($this->cerrar)($this->coordinadora);
    expect($this->entregas->alertarPendientes(30))->toBe(0);

    Carbon::setTestNow(now()->addMinutes(31));
    Artisan::call('corelana:caja:alertar-entregas');
    Artisan::call('corelana:caja:alertar-entregas');
    Carbon::setTestNow();

    $evento = DB::table('eventos_outbox')->where('tipo', 'caja.entrega_pendiente')->sole();
    expect(json_decode($evento->carga, true)['destinatarios'])->toContain($this->coordinadora->uuid, $this->cajero->uuid);
});

it('aísla empresas: otra empresa no ve entregas', function () {
    ($this->cerrar)($this->coordinadora);
    $otra = Empresa::factory()->create();
    $visibles = enEmpresa($otra, fn () => EntregaEfectivo::query()->count());

    expect($visibles)->toBe(0)
        ->and(EntregaEfectivo::query()->count())->toBe(1)
        ->and(SesionCaja::query()->where('estado', 'pendiente_entrega')->count())->toBe(1);
});
