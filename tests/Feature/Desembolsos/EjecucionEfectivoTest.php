<?php

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\HistorialEstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Modelos\Persona;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->servicio = app(ServicioDesembolsos::class);
});

it('entrega en efectivo: crédito vigente con calendario desde la fecha real, movimiento de caja y póliza cuadrada', function () {
    $s = autorizada($this->c);
    $r = $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);

    expect($r->estado)->toBe('ejecutada')->and($r->montoNeto)->toBe('9650.00')->and($r->estadoCredito)->toBe('vigente');

    // Calendario desde la fecha real de desembolso (2026-01-10, hoy de prueba), no la estimada (2026-01-15):
    // 12 cuotas mensuales; 10,000 al 1 % mensual → cuota nivelada 888.49 (10000·0.01/(1−1.01^−12) = 888.4879).
    $credito = creditoDe($s)->refresh();
    expect($credito->estado)->toBe(EstadoCredito::Vigente)
        ->and($credito->fecha_desembolso->toDateString())->toBe('2026-01-10')
        ->and($credito->fecha_primer_pago->toDateString())->toBe('2026-02-10')
        ->and($credito->fecha_vencimiento->toDateString())->toBe('2027-01-10')
        ->and($credito->desembolso_uuid)->toBe($r->desembolsoUuid);
    expect((string) DB::table('versiones_condiciones_credito')->where('credito_id', $credito->id)->value('cuota'))->toBe('888.49');

    /** @var Desembolso $d */
    $d = Desembolso::query()->where('uuid', $r->desembolsoUuid)->firstOrFail();
    expect((string) $d->descuento_apertura)->toBe('200.00')
        ->and((string) $d->descuento_seguro)->toBe('150.00')
        ->and((string) $d->total_descuentos)->toBe('350.00')
        ->and((string) $d->monto_neto_entregado)->toBe('9650.00')
        ->and($d->canal)->toBe('sucursal')
        ->and($d->contabilizacion)->toBe('contabilizado');

    $mov = MovimientoCaja::query()->where('uuid', $d->movimiento_caja_uuid)->firstOrFail();
    expect($mov->tipo)->toBe(TipoMovimientoCaja::DesembolsoEfectivo)->and((string) $mov->monto)->toBe('9650.00');
    // 20,000.00 de fondo − 9,650.00 entregados = 10,350.00
    expect((string) app(ServicioCaja::class)->saldos($this->c['sesion']->fresh())->efectivo)->toBe('10350.00');

    // Póliza: cartera 10,000 al cargo; caja abona 10,000 y se le cargan los descuentos retenidos (350);
    // comisión 200 → 2.4.01 y seguro 150 → 2.3.01. Neto de caja = 9,650.
    expect(partidasPoliza('desembolso.ejecutado', $d->uuid))->toBe([
        '1.1.01' => ['cargo' => '350.00', 'abono' => '10000.00'],
        '1.2.01' => ['cargo' => '10000.00', 'abono' => '0.00'],
        '2.3.01' => ['cargo' => '0.00', 'abono' => '150.00'],
        '2.4.01' => ['cargo' => '0.00', 'abono' => '200.00'],
    ]);
    expect($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Ejecutada)
        ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.desembolso_ejecutado')->count())->toBe(1);
});

it('es idempotente: la misma Idempotency-Key dos veces produce un solo desembolso y una sola activación', function () {
    $s = autorizada($this->c);
    $clave = claveIdempotencia();
    $a = $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], $clave, $this->c['caja']->uuid);
    $b = $this->servicio->ejecutarEfectivo($s->fresh(), $this->c['cajero'], $clave, $this->c['caja']->uuid);
    // Otra clave sobre la misma solicitud: idempotente por solicitud (devuelve el desembolso existente).
    $c = $this->servicio->ejecutarEfectivo($s->fresh(), $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);

    expect($b->desembolsoUuid)->toBe($a->desembolsoUuid)->and($c->desembolsoUuid)->toBe($a->desembolsoUuid)
        ->and(Desembolso::query()->count())->toBe(1)
        ->and(MovimientoCaja::query()->where('tipo', 'desembolso_efectivo')->count())->toBe(1)
        ->and(DB::table('movimientos_credito')->where('credito_id', $s->credito_id)->where('tipo', 'desembolso')->count())->toBe(1);
});

it('sin efectivo suficiente en la caja la solicitud queda en proceso con observación y luego se completa', function () {
    $s = autorizada($this->c, ['monto' => '20000.00']);
    // neto = 20,000 − 400 (2 %) − 150 = 19,450.00; la caja tiene 20,000.00 → alcanza. Retiramos efectivo primero.
    DB::transaction(fn () => app(ServicioCaja::class)->registrarMovimiento(new RegistroMovimientoCaja(
        $this->c['sesion']->uuid, TipoMovimientoCaja::EgresoAutorizado, '15000.00', MedioCaja::Efectivo, $this->c['cajero'], concepto: 'Retiro de prueba', autorizadoPor: $this->c['autorizador_usuario'], cuentaContrapartida: '2.3.05',
    )));

    $r = $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);
    expect($r->estado)->toBe('en_proceso')->and($r->desembolsoUuid)->toBeNull()
        ->and(collect($r->observaciones)->pluck('codigo')->all())->toContain('efectivo_insuficiente')
        ->and(creditoDe($s)->estado)->toBe(EstadoCredito::PendienteDesembolso)
        ->and(Desembolso::query()->count())->toBe(0);

    DB::transaction(fn () => app(ServicioCaja::class)->registrarMovimiento(new RegistroMovimientoCaja(
        $this->c['sesion']->uuid, TipoMovimientoCaja::IngresoOtro, '15000.00', MedioCaja::Efectivo, $this->c['cajero'], concepto: 'Fondeo de prueba', autorizadoPor: $this->c['autorizador_usuario'], cuentaContrapartida: '2.3.05',
    )));
    $r = $this->servicio->ejecutarEfectivo($s->fresh(), $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);
    expect($r->estado)->toBe('ejecutada')->and($r->montoNeto)->toBe('19450.00');
});

it('rechaza la ejecución si la persona quedó bloqueada después de autorizar y registra el rechazo', function () {
    $s = autorizada($this->c);
    app(GestionarBloqueos::class)->bloquear(Persona::query()->findOrFail($s->persona_id), TipoBloqueo::Impago, 'Impago en otro crédito', autorizadoPor: $this->c['usuario']->id);

    expect(fn () => $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid))
        ->toThrow(ErrorDesembolso::class, 'bloqueo vigente');

    $rechazo = HistorialEstadoSolicitudDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('evento', 'rechazo_bloqueo')->firstOrFail();
    expect($rechazo->datos['momento'])->toBe('ejecucion')
        ->and($rechazo->motivo)->toContain('persona_bloqueada')
        ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Autorizada)
        ->and(creditoDe($s)->estado)->toBe(EstadoCredito::PendienteDesembolso)
        ->and(Desembolso::query()->count())->toBe(0);
});

it('no ejecuta una solicitud pendiente (sin autorizar) ni con un método distinto', function () {
    $s = solicitudDesembolso($this->c);
    expect(fn () => $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid))->toThrow(ErrorDesembolso::class, 'pendiente');
    expect(fn () => $this->servicio->ejecutarDocumento($s, $this->c['cajero'], claveIdempotencia(), 'CHQ-1'))->toThrow(ErrorDesembolso::class, 'cheque');
});

it('hace inmutable el desembolso ejecutado (solo admite asignar el corte una vez)', function () {
    $s = autorizada($this->c);
    $r = $this->servicio->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);
    $id = Desembolso::query()->where('uuid', $r->desembolsoUuid)->value('id');

    expect(fn () => DB::transaction(fn () => DB::update('UPDATE desembolsos SET monto_neto_entregado = 1 WHERE id = ?', [$id])))->toThrow(Exception::class, 'inmutable');
    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM desembolsos WHERE id = ?', [$id])))->toThrow(Exception::class, 'inmutable');
    $corte = corteAbiertoPrueba($this->c['empresa']->id, 'cartera');
    $otro = corteAbiertoPrueba($this->c['empresa']->id, 'caja');
    expect(DB::update('UPDATE desembolsos SET corte_id = ? WHERE id = ?', [$corte, $id]))->toBe(1);
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE desembolsos SET corte_id = ? WHERE id = ?', [$otro, $id])))->toThrow(Exception::class, 'inmutable');
});
