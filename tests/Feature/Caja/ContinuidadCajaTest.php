<?php

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * ADR 0006 — operación continua: un cobro o desembolso de campo nunca se rechaza por el estado de
 * la caja; entra a una sesión de continuidad (o a una caja provisional), con alerta, y se entrega
 * a la coordinadora como cualquier sesión. Montos a mano en cada caso.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '0.00']);
    $this->gestor = User::factory()->create();
    [$this->boveda, $this->coordinadora, $this->sesionBoveda] = E::boveda();
    $this->servicio = app(ServicioCaja::class);
    $this->cobrar = fn (SesionCaja $sesion, string $monto, ?string $origen = null) => DB::transaction(fn () => $this->servicio->registrarMovimiento(new RegistroMovimientoCaja(
        $sesion->uuid, TipoMovimientoCaja::IngresoPago, $monto, MedioCaja::Efectivo, $this->gestor,
        origenTipo: 'pago', origenUuid: $origen ?? (string) Str::uuid7(),
    )));
});

it('cobro con la caja pendiente de entrega: entra a continuidad ligada a la sesión pendiente y alerta al supervisor', function () {
    $supervisor = usuarioConPermisosYRolSupervisor($this->empresa, Sucursal::query()->findOrFail($this->caja->sucursal_id));
    $sesion = E::abrir($this->caja, $this->gestor);
    ($this->cobrar)($sesion, '300.00');
    E::cerrar($sesion, $this->gestor, '300.00', null, $this->coordinadora, recibir: false);
    expect($sesion->fresh()->estado)->toBe(EstadoSesionCaja::PendienteEntrega);

    $origen = (string) Str::uuid7();
    $mov = ($this->cobrar)($sesion, '150.00', $origen);
    $continuidad = SesionCaja::query()->findOrFail($mov->sesion_id);

    expect($continuidad->es_continuidad)->toBeTrue()
        ->and($continuidad->numero_ciclo)->toBeNull()
        ->and($continuidad->sesion_origen_id)->toBe($sesion->id)
        ->and($continuidad->usuario_id)->toBe($this->gestor->id)
        ->and((bool) $mov->metadatos['continuidad'])->toBeTrue()
        ->and((string) $this->servicio->saldoEfectivo($continuidad))->toBe('150.00')
        ->and($sesion->fresh()->estado)->toBe(EstadoSesionCaja::PendienteEntrega)
        ->and($this->caja->fresh()->ultimo_evento_ciclo)->toBe('apertura'); // el ciclo estricto no se toca

    $alerta = DB::table('eventos_outbox')->where('tipo', 'caja.cobro_en_continuidad')->sole();
    $carga = json_decode($alerta->carga, true);
    expect($carga['movimiento'])->toBe($mov->uuid)
        ->and($carga['sesion_origen'])->toBe($sesion->uuid)
        ->and($carga['destinatarios'])->toContain($supervisor->uuid);

    // Reenvío del mismo cobro (idempotente): mismo movimiento, sin duplicar.
    expect(($this->cobrar)($sesion, '150.00', $origen)->id)->toBe($mov->id);
    // Un segundo cobro reutiliza la misma sesión de continuidad.
    expect(($this->cobrar)($sesion, '50.00')->sesion_id)->toBe($continuidad->id);
});

it('cobro sin sesión abierta (caja cerrada o en corte) también se registra', function () {
    $sesion = E::abrir($this->caja, $this->gestor);
    app(ServicioSesionesCaja::class)->iniciarCorte($sesion->uuid, $this->gestor);
    $enCorte = ($this->cobrar)($sesion, '40.00');
    expect(SesionCaja::query()->findOrFail($enCorte->sesion_id)->es_continuidad)->toBeTrue();

    app(ServicioSesionesCaja::class)->reanudar($sesion->uuid, $this->gestor);
    E::cerrar($sesion, $this->gestor, '0.00');
    expect($sesion->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada);

    // Caja cerrada: sesionParaOperar entrega la de continuidad; el cobro entra.
    $destino = DB::transaction(fn () => $this->servicio->sesionParaOperar($this->gestor));
    $mov = ($this->cobrar)($destino, '75.00');
    expect($mov->sesion_id)->toBe($enCorte->sesion_id)
        ->and((string) $this->servicio->saldoEfectivo($destino))->toBe('115.00'); // 40 + 75
});

it('el efectivo en continuidad se incluye en la siguiente entrega a la coordinadora', function () {
    $sesion = E::abrir($this->caja, $this->gestor);
    E::cerrar($sesion, $this->gestor, '0.00');
    $continuidad = DB::transaction(fn () => $this->servicio->sesionParaOperar($this->gestor));
    ($this->cobrar)($continuidad, '200.00');
    ($this->cobrar)($continuidad, '120.50');

    E::cerrar($continuidad, $this->gestor, '320.50', null, $this->coordinadora);
    $entrega = EntregaEfectivo::query()->where('sesion_id', $continuidad->id)->sole();

    expect((string) $entrega->monto)->toBe('320.50')
        ->and($entrega->estado->value)->toBe('recibida')
        ->and($continuidad->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
        ->and((string) $this->servicio->saldoEfectivo($this->sesionBoveda))->toBe('320.50')
        ->and($this->caja->fresh()->ultimo_evento_ciclo)->toBe('cierre');

    // Tras cerrar la continuidad el ciclo normal sigue: apertura normal con número consecutivo.
    expect(E::abrir($this->caja, $this->gestor)->numero_ciclo)->toBe(2);
});

it('el ciclo estricto sigue impidiendo doble apertura y doble cierre normales con continuidad abierta', function () {
    $sesion = E::abrir($this->caja, $this->gestor);
    ($this->cobrar)($sesion, '10.00');
    E::cerrar($sesion, $this->gestor, '10.00', null, $this->coordinadora, recibir: false);
    ($this->cobrar)($sesion, '5.00'); // continuidad abierta

    expect(fn () => E::abrir($this->caja, $this->gestor))->toThrow(ErrorCaja::class, 'pendiente de entrega')
        ->and(fn () => E::cerrar($sesion, $this->gestor, '10.00', null, $this->coordinadora))->toThrow(ErrorCaja::class, 'ya fue cerrada');
    // En la base: una segunda sesión NORMAL viva es imposible; la continuidad es la excepción documentada.
    expect(E::errorBd(fn () => DB::table('sesiones_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'caja_id' => $this->caja->id, 'folio' => 'X-N', 'numero_ciclo' => 2,
        'usuario_id' => $this->gestor->id, 'estado' => 'abierta', 'exclusiva_usuario' => false, 'fecha_operativa' => now()->toDateString(),
        'moneda' => 'MXN', 'fondo_esperado' => '0', 'fondo_contado' => '0', 'abierta_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toContain('sin cerrar');
});

it('ningún cobro o desembolso de campo se rechaza por estado; los límites solo alertan', function () {
    $caja = E::caja(['fondo_fijo' => '0.00', 'limite_efectivo' => '100.00', 'permite_desembolsos' => true]);
    $sesion = E::abrir($caja, $this->gestor);
    E::cerrar($sesion, $this->gestor, '0.00');

    foreach (['abierta_no', 'cerrada'] as $_) {
        $mov = ($this->cobrar)($sesion, '80.00');
        expect(SesionCaja::query()->findOrFail($mov->sesion_id)->es_continuidad)->toBeTrue();
    }
    // 160 > límite 100: alerta, no bloqueo.
    expect(DB::table('eventos_outbox')->where('tipo', 'caja.limite_efectivo_excedido')->count())->toBeGreaterThanOrEqual(1);

    // Desembolso de campo mayor al efectivo registrado en continuidad: se registra con alerta.
    $desembolso = DB::transaction(fn () => $this->servicio->registrarMovimiento(new RegistroMovimientoCaja(
        $sesion->uuid, TipoMovimientoCaja::DesembolsoEfectivo, '500.00', MedioCaja::Efectivo, $this->gestor,
        origenTipo: 'desembolso', origenUuid: (string) Str::uuid7(),
    )));
    expect((bool) $desembolso->metadatos['alerta_efectivo_insuficiente'])->toBeTrue()
        ->and(DB::table('eventos_outbox')->where('tipo', 'caja.efectivo_insuficiente_continuidad')->count())->toBe(1);

    // Los movimientos administrativos sí respetan el estado (no son operación de campo).
    expect(fn () => DB::transaction(fn () => $this->servicio->registrarMovimiento(new RegistroMovimientoCaja(
        $sesion->uuid, TipoMovimientoCaja::IngresoOtro, '1.00', MedioCaja::Efectivo, $this->gestor, cuentaContrapartida: '4.3.02',
    ))))->toThrow(ErrorCaja::class, 'no admite movimientos');
});

it('usuario sin caja que cobra: se le crea una caja provisional marcada para el supervisor', function () {
    $sucursal = Sucursal::query()->findOrFail($this->caja->sucursal_id);
    $nuevo = User::factory()->create();
    $sesion = DB::transaction(fn () => $this->servicio->sesionParaOperar($nuevo, null, $sucursal->id));
    $caja = Caja::query()->findOrFail($sesion->caja_id);

    expect($caja->es_provisional)->toBeTrue()
        ->and($sesion->es_continuidad)->toBeTrue()
        ->and($this->servicio->cajaOperativaDe($nuevo)->id)->toBe($caja->id)
        ->and(DB::table('eventos_outbox')->where('tipo', 'caja.caja_provisional_creada')->count())->toBe(1);
    // Segunda llamada: misma caja y sesión.
    expect(DB::transaction(fn () => $this->servicio->sesionParaOperar($nuevo))->id)->toBe($sesion->id);
});

it('seguridad sí rechaza: sin caja.efectivo.operar no se registra efectivo (403)', function () {
    $sesion = E::abrir($this->caja, $this->gestor);
    E::cerrar($sesion, $this->gestor, '0.00');
    $this->autorizador->denegadosPorUsuario[$this->gestor->id] = [Permisos::EFECTIVO_OPERAR];

    expect(fn () => ($this->cobrar)($sesion, '10.00'))->toThrow(AuthorizationException::class)
        ->and(fn () => DB::transaction(fn () => $this->servicio->sesionParaOperar($this->gestor)))->toThrow(AuthorizationException::class)
        ->and(MovimientoCaja::query()->where('tipo', 'ingreso_pago')->count())->toBe(0);
});

/** Supervisor con rol y ámbito en la sucursal (destinatario de alertas de continuidad). */
function usuarioConPermisosYRolSupervisor(Empresa $empresa, Sucursal $sucursal): User
{
    $usuario = User::factory()->create();
    asignarAmbito($usuario, $empresa, $sucursal, crearRolConPermisos($empresa, [Permisos::SESION_VER], 'supervisor'));

    return $usuario;
}
