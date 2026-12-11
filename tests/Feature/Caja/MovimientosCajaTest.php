<?php

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '1000.00', 'limite_efectivo' => '5000.00']);
    $this->cajero = User::factory()->create();
    $this->supervisor = User::factory()->create();
    $this->sesion = E::abrir($this->caja, $this->cajero, '1000.00');
    $this->servicio = app(ServicioCaja::class);
});

it('hace inmutables los movimientos: UPDATE y DELETE directos fallan en PostgreSQL', function () {
    $movimiento = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '250.00');

    expect(E::errorBd(fn () => DB::update('UPDATE movimientos_caja SET monto = 1 WHERE id = ?', [$movimiento->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM movimientos_caja WHERE id = ?', [$movimiento->id])))->toContain('inmutable')
        ->and(fn () => $movimiento->forceFill(['concepto' => 'x'])->save())->toThrow(LogicException::class);

    expect((string) $movimiento->fresh()->monto)->toBe('250.00');
});

it('impide que el efectivo quede negativo y no mezcla otros medios en el saldo de efectivo', function () {
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '700.00', MedioCaja::Tarjeta);

    expect(fn () => E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::DesembolsoEfectivo, '1000.01'))
        ->toThrow(ErrorCaja::class, 'Efectivo insuficiente');

    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::DesembolsoEfectivo, '1000.00');
    $saldos = $this->servicio->saldos($this->sesion);

    expect((string) $saldos->efectivo)->toBe('0.00')
        ->and((string) $saldos->porMedio['tarjeta']['entradas'])->toBe('700.00')
        ->and((string) $saldos->porMedio['efectivo']['salidas'])->toBe('1000.00')
        ->and(MovimientoCaja::query()->where('sesion_id', $this->sesion->id)->count())->toBe(3);
});

it('es idempotente por hecho de origen: el mismo pago no se registra dos veces', function () {
    $pago = (string) Str::uuid7();
    $extra = ['origenTipo' => 'pago', 'origenUuid' => $pago];

    $primero = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '480.00', extra: $extra);
    $segundo = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '480.00', extra: $extra);

    expect($segundo->id)->toBe($primero->id)
        ->and(MovimientoCaja::query()->where('origen_uuid', $pago)->count())->toBe(1);

    expect(fn () => E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '480.01', extra: $extra))
        ->toThrow(ErrorCaja::class, 'datos distintos');

    // Garantía final: índice único por origen.
    expect(E::errorBd(fn () => DB::table('movimientos_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'sesion_id' => $this->sesion->id, 'caja_id' => $this->caja->id,
        'tipo' => 'ingreso_pago', 'naturaleza' => 'entrada', 'medio' => 'efectivo', 'monto' => '480.00', 'moneda' => 'MXN',
        'origen_tipo' => 'pago', 'origen_uuid' => $pago, 'fecha_valor' => '2026-12-11', 'registrado_en' => now(), 'usuario_id' => $this->cajero->id,
    ])))->toContain('movimientos_caja_origen_unico');
});

it('valida en PostgreSQL monto positivo, naturaleza coherente y sesión viva', function () {
    $base = [
        'empresa_id' => $this->empresa->id, 'sesion_id' => $this->sesion->id, 'caja_id' => $this->caja->id,
        'medio' => 'efectivo', 'moneda' => 'MXN', 'fecha_valor' => '2026-12-11', 'usuario_id' => $this->cajero->id,
    ];
    $insertar = fn (array $cambios) => DB::table('movimientos_caja')->insert($cambios + $base + ['uuid' => (string) Str::uuid7(), 'registrado_en' => now()]);

    expect(E::errorBd(fn () => $insertar(['tipo' => 'ingreso_otro', 'naturaleza' => 'entrada', 'monto' => '0'])))->toContain('movimientos_caja_monto_chk')
        ->and(E::errorBd(fn () => $insertar(['tipo' => 'ingreso_otro', 'naturaleza' => 'salida', 'monto' => '5'])))->toContain('movimientos_caja_tipo_chk')
        ->and(E::errorBd(fn () => $insertar(['tipo' => 'reverso', 'naturaleza' => 'salida', 'monto' => '5'])))->toContain('movimientos_caja_reverso_chk');

    E::cerrar($this->sesion, $this->cajero, '1000.00');
    expect(E::errorBd(fn () => $insertar(['tipo' => 'ingreso_otro', 'naturaleza' => 'entrada', 'monto' => '5'])))->toContain('no admite movimientos');
});

it('revierte con un movimiento opuesto dejando intacto el original y el saldo correcto', function () {
    $egreso = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::EgresoAutorizado, '300.00', extra: [
        'autorizadoPor' => $this->supervisor, 'concepto' => 'Papelería', 'cuentaContrapartida' => '5.3.01',
    ]);
    expect((string) $this->servicio->saldoEfectivo($this->sesion))->toBe('700.00');

    $reverso = DB::transaction(fn () => $this->servicio->reversarMovimiento($egreso->uuid, $this->cajero, 'Captura duplicada', $this->supervisor));

    expect($reverso->tipo)->toBe(TipoMovimientoCaja::Reverso)
        ->and($reverso->naturaleza)->toBe(NaturalezaMovimiento::Entrada)
        ->and($reverso->movimiento_revertido_id)->toBe($egreso->id)
        ->and((string) $egreso->fresh()->monto)->toBe('300.00')
        ->and($egreso->fresh()->tipo)->toBe(TipoMovimientoCaja::EgresoAutorizado)
        ->and((string) $this->servicio->saldoEfectivo($this->sesion))->toBe('1000.00');

    // La póliza del egreso se revirtió (caja.egreso_autorizado + reverso contable).
    $original = Poliza::query()->where('evento_tipo', 'caja.egreso_autorizado')->where('evento_uuid', $egreso->uuid)->sole();
    expect(Poliza::query()->where('poliza_reversada_id', $original->id)->exists())->toBeTrue();

    expect(fn () => DB::transaction(fn () => $this->servicio->reversarMovimiento($egreso->uuid, $this->cajero, 'Otra vez', $this->supervisor)))
        ->toThrow(ErrorCaja::class, 'ya fue revertido');
    expect(fn () => DB::transaction(fn () => $this->servicio->reversarMovimiento($reverso->uuid, $this->cajero, 'Reverso de reverso', $this->supervisor)))
        ->toThrow(ErrorCaja::class);
});

it('los dominios de origen revierten su movimiento de forma idempotente y sin póliza de Caja', function () {
    $pago = (string) Str::uuid7();
    E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '150.00', extra: ['origenTipo' => 'pago', 'origenUuid' => $pago]);

    $r1 = DB::transaction(fn () => $this->servicio->reversarMovimientoDeOrigen('pago', $pago, TipoMovimientoCaja::IngresoPago, $this->cajero, 'pagos.pago_reversado'));
    $r2 = DB::transaction(fn () => $this->servicio->reversarMovimientoDeOrigen('pago', $pago, TipoMovimientoCaja::IngresoPago, $this->cajero, 'pagos.pago_reversado'));

    expect($r2->id)->toBe($r1->id)
        ->and((string) $this->servicio->saldoEfectivo($this->sesion))->toBe('1000.00')
        ->and(Poliza::query()->count())->toBe(0);

    // Un ingreso de pago no se revierte desde la API de Caja.
    $otro = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '20.00');
    expect(fn () => DB::transaction(fn () => $this->servicio->reversarMovimiento($otro->uuid, $this->cajero, 'No', $this->supervisor)))
        ->toThrow(ErrorCaja::class, 'no se revierte desde Caja');
});

it('exige supervisor distinto y con permiso/límite para egresos y retiros', function () {
    $egreso = fn (?User $sup, string $monto = '100.00') => E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::RetiroAutorizado, $monto, extra: ['autorizadoPor' => $sup]);

    expect(fn () => $egreso(null))->toThrow(ErrorCaja::class, 'supervisor')
        ->and(fn () => $egreso($this->cajero))->toThrow(ErrorCaja::class, 'Nadie puede autorizar');

    $this->autorizador->limites[Permisos::EGRESO_AUTORIZAR] = '50.00';
    expect(fn () => $egreso($this->supervisor))->toThrow(AuthorizationException::class);

    $this->autorizador->limites = [];
    $movimiento = $egreso($this->supervisor);
    expect($movimiento->autorizado_por)->toBe($this->supervisor->id);

    $poliza = Poliza::query()->where('evento_uuid', $movimiento->uuid)->sole();
    $partidas = PartidaContable::query()->where('poliza_id', $poliza->id)->get();
    $cargos = Decimal::sumar($partidas->map(fn ($p) => (string) $p->cargo));
    $abonos = Decimal::sumar($partidas->map(fn ($p) => (string) $p->abono));
    $abonoCaja = $partidas->first(fn ($p) => ! Decimal::de((string) $p->abono)->isZero());

    expect((string) $cargos)->toBe('100.00')
        ->and((string) $abonos)->toBe('100.00')
        ->and($abonoCaja->tercero_tipo)->toBe('caja');
});

it('registra ingresos propios con póliza caja.ingreso_otro cuadrada y alerta de límite de efectivo', function () {
    $ingreso = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoOtro, '4500.00', extra: ['cuentaContrapartida' => '4.3.02', 'concepto' => 'Venta de activo']);

    $poliza = Poliza::query()->where('evento_tipo', 'caja.ingreso_otro')->where('evento_uuid', $ingreso->uuid)->sole();
    $cargos = PartidaContable::query()->where('poliza_id', $poliza->id)->pluck('cargo')->map(fn ($v) => (string) $v)->all();
    $abonos = PartidaContable::query()->where('poliza_id', $poliza->id)->pluck('abono')->map(fn ($v) => (string) $v)->all();

    expect($poliza->estado->value)->toBe('contabilizada')
        ->and($cargos)->toContain('4500.00')
        ->and($abonos)->toContain('4500.00')
        ->and($ingreso->metadatos['alerta_limite_efectivo'] ?? false)->toBeTrue()
        ->and(DB::table('eventos_outbox')->where('tipo', 'caja.limite_efectivo_excedido')->count())->toBe(1);
});

it('valida políticas de la caja, operador y tipos registrables', function () {
    $sinPagos = E::caja(['permite_pagos' => false, 'permite_desembolsos' => false]);
    $otroCajero = User::factory()->create();
    $sesion = E::abrir($sinPagos, $otroCajero);

    expect(fn () => E::movimiento($sesion, $otroCajero, TipoMovimientoCaja::IngresoPago, '1.00'))->toThrow(ErrorCaja::class, 'no recibe pagos')
        ->and(fn () => E::movimiento($sesion, $otroCajero, TipoMovimientoCaja::DesembolsoEfectivo, '1.00'))->toThrow(ErrorCaja::class, 'no realiza desembolsos');

    // Operar la sesión de otro cajero exige caja.sesion.operar_otras.
    $this->autorizador->permisosDenegados = [Permisos::SESION_OPERAR_OTRAS];
    expect(fn () => E::movimiento($this->sesion, $otroCajero, TipoMovimientoCaja::IngresoPago, '1.00'))->toThrow(AuthorizationException::class);
    $this->autorizador->permisosDenegados = [];
    expect(E::movimiento($this->sesion, $otroCajero, TipoMovimientoCaja::IngresoPago, '1.00')->usuario_id)->toBe($otroCajero->id);

    expect(fn () => DB::transaction(fn () => $this->servicio->registrarMovimiento(new RegistroMovimientoCaja(
        $this->sesion->uuid, TipoMovimientoCaja::AjusteSobrante, '1.00', MedioCaja::Efectivo, $this->cajero,
    ))))->toThrow(ErrorCaja::class, 'internamente');

    expect(fn () => DB::transaction(fn () => $this->servicio->registrarMovimiento(new RegistroMovimientoCaja(
        $this->sesion->uuid, TipoMovimientoCaja::IngresoPago, '1.00', MedioCaja::Efectivo, $this->cajero,
    ))))->toThrow(ErrorCaja::class, 'origen');
});

it('rechaza montos float, negativos o con más de dos decimales', function () {
    $crear = fn (mixed $monto) => new RegistroMovimientoCaja($this->sesion->uuid, TipoMovimientoCaja::IngresoOtro, $monto, MedioCaja::Efectivo, $this->cajero);

    expect(fn () => $crear(10.5))->toThrow(InvalidArgumentException::class, 'float')
        ->and(fn () => $crear('-5.00'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $crear('0'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $crear('1.005'))->toThrow(InvalidArgumentException::class)
        ->and((string) $crear('7')->monto)->toBe('7.00');
});
