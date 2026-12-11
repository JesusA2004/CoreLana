<?php

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\ComprobanteCaja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\DispositivoCaja;
use App\Dominios\Caja\Modelos\HistorialSesionCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '1500.00']);
    $this->cajero = User::factory()->create();
    $this->supervisor = User::factory()->create();
});

it('abre la sesión con conteo que coincide con el fondo asignado', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1500.00');

    expect($sesion->estado)->toBe(EstadoSesionCaja::Abierta)
        ->and((string) $sesion->fondo_esperado)->toBe('1500.00')
        ->and((string) $sesion->fondo_contado)->toBe('1500.00')
        ->and($sesion->fecha_operativa->toDateString())->toBe(now('America/Mexico_City')->toDateString())
        ->and($sesion->folio)->toStartWith($this->caja->codigo.'-')
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($sesion))->toBe('1500.00')
        ->and(MovimientoCaja::query()->where('sesion_id', $sesion->id)->sole()->tipo)->toBe(TipoMovimientoCaja::FondoInicial)
        ->and(ArqueoCaja::query()->where('sesion_id', $sesion->id)->sole()->detalle()->count())->toBeGreaterThan(0)
        ->and(ComprobanteCaja::query()->where('sesion_id', $sesion->id)->sole()->folio)->toBe('CC-00000001')
        ->and(HistorialSesionCaja::query()->where('sesion_id', $sesion->id)->sole()->estado_nuevo)->toBe(EstadoSesionCaja::Abierta);
});

it('impide una segunda sesión viva en la misma caja (servicio e índice único parcial)', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1500.00');

    expect(fn () => E::abrir($this->caja, User::factory()->create(), '1500.00'))
        ->toThrow(ErrorCaja::class, 'ya tiene una sesión abierta');

    $error = E::errorBd(fn () => DB::table('sesiones_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'caja_id' => $this->caja->id, 'folio' => 'X-1', 'numero_ciclo' => 2,
        'usuario_id' => User::factory()->create()->id, 'estado' => 'en_corte', 'exclusiva_usuario' => false,
        'fecha_operativa' => '2026-12-11', 'moneda' => 'MXN', 'fondo_esperado' => '0', 'fondo_contado' => '0',
        'abierta_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));
    // El trigger de ciclo rechaza abrir sobre una caja sin cerrar (y el índice único parcial respalda).
    expect($error)->toContain('sesión sin cerrar');

    // Tras cerrar, la caja vuelve a poder abrirse.
    E::cerrar($sesion, $this->cajero, '1500.00');
    expect(E::abrir($this->caja, $this->cajero)->estado)->toBe(EstadoSesionCaja::Abierta);
});

it('aplica la política de una sesión por usuario (servicio e índice)', function () {
    E::abrir($this->caja, $this->cajero, '1500.00');
    $otra = E::caja();

    expect(fn () => E::abrir($otra, $this->cajero))->toThrow(ErrorCaja::class, 'otra sesión de caja sin cerrar');

    $error = E::errorBd(fn () => DB::table('sesiones_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'caja_id' => $otra->id, 'folio' => 'X-2', 'numero_ciclo' => 1,
        'usuario_id' => $this->cajero->id, 'estado' => 'abierta', 'exclusiva_usuario' => true,
        'fecha_operativa' => '2026-12-11', 'moneda' => 'MXN', 'fondo_esperado' => '0', 'fondo_contado' => '0',
        'abierta_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));
    expect($error)->toContain('sesiones_caja_una_viva_por_usuario');

    // Una caja sin la política permite al mismo usuario operar otra sesión si la previa no es exclusiva.
    $libre1 = E::caja(['una_sesion_por_usuario' => false]);
    $libre2 = E::caja(['una_sesion_por_usuario' => false]);
    $usuario = User::factory()->create();
    E::abrir($libre1, $usuario);
    expect(E::abrir($libre2, $usuario)->estado)->toBe(EstadoSesionCaja::Abierta);
});

it('exige autorización de un supervisor distinto si el conteo inicial no coincide', function () {
    expect(fn () => E::abrir($this->caja, $this->cajero, '1450.00'))
        ->toThrow(ErrorCaja::class, 'requiere la autorización de un supervisor');
    expect(fn () => E::abrir($this->caja, $this->cajero, '1450.00', $this->cajero))
        ->toThrow(ErrorCaja::class, 'Nadie puede autorizar');

    $this->autorizador->denegadosPorUsuario[$this->supervisor->id] = [Permisos::SESION_AUTORIZAR_APERTURA];
    expect(fn () => E::abrir($this->caja, $this->cajero, '1450.00', $this->supervisor))->toThrow(AuthorizationException::class);
    $this->autorizador->denegadosPorUsuario = [];

    expect(SesionCaja::query()->count())->toBe(0);

    $sesion = E::abrir($this->caja, $this->cajero, '1450.00', $this->supervisor);
    $diferencia = DiferenciaCaja::query()->where('sesion_id', $sesion->id)->sole();

    expect($sesion->apertura_autorizada_por)->toBe($this->supervisor->id)
        ->and($diferencia->tipo->value)->toBe('faltante')
        ->and((string) $diferencia->monto)->toBe('50.00')
        ->and($diferencia->estado)->toBe(EstadoDiferenciaCaja::Registrada)
        ->and($diferencia->origen->value)->toBe('apertura')
        // 1500 de fondo − 50 de faltante = 1450 contado
        ->and((string) app(ServicioCaja::class)->saldoEfectivo($sesion))->toBe('1450.00');
});

it('toma como fondo esperado el efectivo que quedó al cerrar (0 tras la entrega total)', function () {
    $sesion = E::abrir($this->caja, $this->cajero, '1500.00');
    E::movimiento($sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '320.50');
    E::cerrar($sesion, $this->cajero, '1820.50');

    expect((string) app(ServicioSesionesCaja::class)->fondoEsperado($this->caja))->toBe('0.00');
    expect(fn () => E::abrir($this->caja, $this->cajero, '1500.00'))->toThrow(ErrorCaja::class, 'supervisor');
    expect((string) E::abrir($this->caja, $this->cajero)->fondo_esperado)->toBe('0.00');
});

it('cancela solo sesiones sin movimientos operativos y respeta la máquina de estados', function () {
    $servicio = app(ServicioSesionesCaja::class);
    $sesion = E::abrir($this->caja, $this->cajero, '1500.00');
    // Con efectivo no se cancela: debe cerrarse y entregarse.
    expect(fn () => $servicio->cancelar($sesion->uuid, $this->cajero, 'Apertura por error'))->toThrow(ErrorCaja::class, 'tiene efectivo');
    E::cerrar($sesion, $this->cajero, '1500.00');

    $vacia = E::abrir($this->caja, $this->cajero);
    $cancelada = $servicio->cancelar($vacia->uuid, $this->cajero, 'Apertura por error');
    expect($cancelada->estado)->toBe(EstadoSesionCaja::Cancelada)
        ->and($this->caja->fresh()->ultimo_evento_ciclo)->toBe('cierre');

    $otra = E::abrir($this->caja, $this->cajero);
    E::movimiento($otra, $this->cajero, TipoMovimientoCaja::IngresoPago, '10.00');
    expect(fn () => $servicio->cancelar($otra->uuid, $this->cajero, 'No procede'))->toThrow(ErrorCaja::class, 'con movimientos');

    $servicio->iniciarCorte($otra->uuid, $this->cajero);
    expect(fn () => E::movimiento($otra, $this->cajero, TipoMovimientoCaja::IngresoOtro, '5.00', extra: ['cuentaContrapartida' => '4.3.02']))->toThrow(ErrorCaja::class, 'en_corte');
    expect(fn () => $servicio->cancelar($otra->uuid, $this->cajero, 'No procede'))->toThrow(ErrorCaja::class);
    $servicio->reanudar($otra->uuid, $this->cajero);
    expect(E::movimiento($otra, $this->cajero, TipoMovimientoCaja::IngresoPago, '5.00')->monto->__toString())->toBe('5.00');

    $estados = HistorialSesionCaja::query()->where('sesion_id', $otra->id)->orderBy('id')->get()->map(fn ($h) => $h->estado_nuevo->value)->all();
    expect($estados)->toBe(['abierta', 'en_corte', 'abierta']);
});

it('exige dispositivo autorizado cuando la caja lo requiere', function () {
    $caja = E::caja(['requiere_dispositivo_autorizado' => true]);
    E::asignar($caja, $this->cajero);
    $dispositivo = Dispositivo::query()->create(['identificador_hash' => str_repeat('a', 64), 'plataforma' => 'android', 'usuario_id' => $this->cajero->id, 'estado' => 'autorizado']);
    $abrir = fn (?int $dispositivoId) => app(ServicioSesionesCaja::class)->abrir(new DatosAperturaSesion($caja->uuid, $this->cajero, ConteoEfectivo::vacio(), $dispositivoId));

    expect(fn () => $abrir(null))->toThrow(ErrorCaja::class, 'dispositivo');
    expect(fn () => $abrir($dispositivo->id))->toThrow(ErrorCaja::class, 'dispositivo');

    DispositivoCaja::query()->create(['caja_id' => $caja->id, 'dispositivo_id' => $dispositivo->id]);
    expect($abrir($dispositivo->id)->dispositivo_id)->toBe($dispositivo->id);
});

it('rechaza abrir cajas inactivas y denominaciones inexistentes', function () {
    $inactiva = E::caja(['estado' => 'suspendida']);
    expect(fn () => E::abrir($inactiva, $this->cajero))->toThrow(ErrorCaja::class, 'no está activa');

    E::asignar($this->caja, $this->cajero);
    $conteo = ConteoEfectivo::desdeArreglo([['tipo' => 'billete', 'valor' => '300.00', 'cantidad' => 5]]);
    expect(fn () => app(ServicioSesionesCaja::class)->abrir(new DatosAperturaSesion($this->caja->uuid, $this->cajero, $conteo)))
        ->toThrow(ErrorCaja::class, 'denominación');
});
