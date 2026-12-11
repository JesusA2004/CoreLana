<?php

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\EstadoConciliacionMovimiento;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\ConciliacionBancaria;
use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Modelos\PartidaConciliacion;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ConciliadorBancario;
use App\Dominios\Tesoreria\Servicios\ServicioMovimientos;
use App\Dominios\Tesoreria\Servicios\ServicioTraslados;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    $this->aprobador = User::factory()->create();
    $this->sucursal = Sucursal::factory()->create();
    $this->cuenta = cuentaPrueba(['alias' => 'Concentradora']);
    $this->tesoreria = cuentaPrueba(['alias' => 'Tesorería'], CLABE_BBVA, '012');
    ConfiguracionTesoreria::query()->create(['tolerancia_dias_conciliacion' => 2]);
    $this->conciliador = app(ConciliadorBancario::class);
    $this->traslados = app(ServicioTraslados::class);
});

function remesaEnviada(string $monto, ?string $referencia, string $fecha): Remesa
{
    $t = test()->traslados;
    $r = $t->registrarRemesa(['origen_tipo' => 'sucursal', 'sucursal' => test()->sucursal->uuid, 'cuenta_destino' => test()->cuenta->uuid, 'monto' => $monto, 'medio' => 'deposito', 'referencia' => $referencia], test()->usuario);
    $t->autorizar($r, test()->aprobador);

    /** @var Remesa */
    return $t->enviar($r, test()->aprobador, ['fecha_valor' => $fecha]);
}

function fondeoEnviado(string $monto, string $fecha): TrasladoTesoreria
{
    $t = test()->traslados;
    $f = $t->solicitarFondeo(['cuenta_origen' => test()->cuenta->uuid, 'destino_tipo' => 'sucursal', 'sucursal' => test()->sucursal->uuid, 'monto' => $monto, 'medio' => 'transferencia'], test()->usuario);
    $t->autorizar($f, test()->aprobador);

    return $t->enviar($f, test()->aprobador, ['fecha_valor' => $fecha]);
}

function movimiento(string $fecha, ?string $abono, ?string $cargo = null, ?string $referencia = null, ?CuentaBancaria $cuenta = null): MovimientoBancario
{
    return app(ServicioMovimientos::class)->registrar($cuenta ?? test()->cuenta, [
        'fecha_operacion' => $fecha, 'abono' => $abono ?? '0', 'cargo' => $cargo ?? '0', 'referencia' => $referencia, 'concepto' => 'Movimiento de prueba',
    ]);
}

function estadoMov(MovimientoBancario $m): EstadoConciliacionMovimiento
{
    return app(ServicioMovimientos::class)->estados([$m->id])[$m->id];
}

it('concilia por referencia exacta aunque la fecha esté fuera de la ventana', function () {
    $remesa = remesaEnviada('18500.00', 'FICHA-881', '2026-03-01');
    $mov = movimiento('2026-03-09', '18500.00', null, 'ficha 881');

    $resultado = $this->conciliador->ejecutarAutomatica($this->cuenta);

    expect($resultado)->toBe(['conciliaciones' => 1, 'excepciones' => 0, 'pendientes' => 0])
        ->and(estadoMov($mov))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and($this->conciliador->conciliacionDeOperacion('remesa', $remesa->uuid)?->metodo->value)->toBe('referencia');
    $carga = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'tesoreria.movimiento_conciliado')->value('carga'), true);
    expect($carga['operaciones'][0])->toBe(['tipo' => 'remesa', 'uuid' => $remesa->uuid, 'monto' => '18500.00']);

    // Repetir la corrida no crea nada nuevo.
    expect($this->conciliador->ejecutarAutomatica($this->cuenta)['conciliaciones'])->toBe(0)
        ->and(ConciliacionBancaria::query()->count())->toBe(1);
});

it('concilia por monto y fecha dentro de la tolerancia y deja pendiente fuera de ella', function () {
    $fondeo = fondeoEnviado('25000.00', '2026-03-10');
    $dentro = movimiento('2026-03-12', null, '25000.00');   // 2 días: dentro (tolerancia 2)
    fondeoEnviado('7000.00', '2026-03-10');
    $fuera = movimiento('2026-03-13', null, '7000.00');     // 3 días: fuera

    $resultado = $this->conciliador->ejecutarAutomatica($this->cuenta);

    expect($resultado)->toBe(['conciliaciones' => 1, 'excepciones' => 0, 'pendientes' => 1])
        ->and(estadoMov($dentro))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and(estadoMov($fuera))->toBe(EstadoConciliacionMovimiento::Pendiente)
        ->and($this->conciliador->conciliacionDeOperacion('fondeo', $fondeo->uuid)?->metodo->value)->toBe('monto_fecha')
        ->and($this->conciliador->pendientesDeConciliar($this->cuenta)->pluck('id')->all())->toBe([$fuera->id]);
});

it('nunca elige en silencio: varios candidatos generan excepción', function () {
    remesaEnviada('500.00', null, '2026-04-01');
    remesaEnviada('500.00', null, '2026-04-02');
    $mov = movimiento('2026-04-01', '500.00');

    // Dos movimientos que reclaman la misma única operación.
    remesaEnviada('700.00', null, '2026-04-05');
    $m1 = movimiento('2026-04-05', '700.00');
    $m2 = movimiento('2026-04-06', '700.00');

    $resultado = $this->conciliador->ejecutarAutomatica($this->cuenta);

    expect($resultado['conciliaciones'])->toBe(0)
        ->and($resultado['excepciones'])->toBe(3)
        ->and(estadoMov($mov))->toBe(EstadoConciliacionMovimiento::Excepcion)
        ->and(estadoMov($m1))->toBe(EstadoConciliacionMovimiento::Excepcion)
        ->and(estadoMov($m2))->toBe(EstadoConciliacionMovimiento::Excepcion)
        ->and(PartidaConciliacion::query()->count())->toBe(0);
    $excepcion = $this->conciliador->excepciones($this->cuenta)->where('movimiento_bancario_id', $mov->id)->firstOrFail();
    expect($excepcion->candidatos)->toHaveCount(2);
});

it('marca excepción si la referencia coincide pero el monto no, y concilia N:1 por referencia', function () {
    remesaEnviada('1000.00', 'R-55', '2026-05-01');
    $a = movimiento('2026-05-01', '600.00', null, 'R-55');
    $b = movimiento('2026-05-02', '400.00', null, 'R-55');
    remesaEnviada('300.00', 'R-66', '2026-05-01');
    $c = movimiento('2026-05-01', '299.00', null, 'R-66');

    $resultado = $this->conciliador->ejecutarAutomatica($this->cuenta);

    expect($resultado['conciliaciones'])->toBe(1)
        ->and($resultado['excepciones'])->toBe(1)
        ->and(estadoMov($a))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and(estadoMov($b))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and(estadoMov($c))->toBe(EstadoConciliacionMovimiento::Excepcion);
    $grupo = ConciliacionBancaria::query()->where('estado', 'conciliado')->firstOrFail();
    expect(PartidaConciliacion::query()->where('conciliacion_id', $grupo->id)->where('lado', 'movimiento')->count())->toBe(2)
        ->and((string) $grupo->total_movimientos)->toBe('1000.00');
});

it('concilia y deshace manualmente por API con auditoría, resolviendo la excepción', function () {
    $r1 = remesaEnviada('500.00', null, '2026-04-01');
    remesaEnviada('500.00', null, '2026-04-02');
    $mov = movimiento('2026-04-01', '500.00');
    $this->conciliador->ejecutarAutomatica($this->cuenta);

    $cuerpo = ['movimientos' => [$mov->uuid], 'operaciones' => [['tipo' => 'remesa', 'uuid' => $r1->uuid]], 'motivo' => 'Ficha física coincide'];
    $this->autorizador->denegados = [Permisos::CONCILIACION_MANUAL];
    $this->postJson('/api/v1/tesoreria/conciliaciones/manual', $cuerpo, ['Idempotency-Key' => 'm-0'])->assertForbidden();
    $this->autorizador->denegados = [];

    $uuid = $this->postJson('/api/v1/tesoreria/conciliaciones/manual', $cuerpo, ['Idempotency-Key' => 'm-1'])
        ->assertCreated()->assertJsonPath('data.metodo', 'manual')->assertJsonPath('data.estado', 'conciliado')->json('data.uuid');

    expect(estadoMov($mov))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and(ConciliacionBancaria::query()->where('movimiento_bancario_id', $mov->id)->firstOrFail()->estado->value)->toBe('resuelta');

    // La misma operación no puede conciliarse dos veces.
    $otro = movimiento('2026-04-03', '500.00');
    $this->postJson('/api/v1/tesoreria/conciliaciones/manual', ['movimientos' => [$otro->uuid], 'operaciones' => [['tipo' => 'remesa', 'uuid' => $r1->uuid]]], ['Idempotency-Key' => 'm-2'])
        ->assertStatus(409)->assertJsonPath('codigo', 'tesoreria.operacion_conciliada');

    $this->postJson("/api/v1/tesoreria/conciliaciones/{$uuid}/deshacer", ['motivo' => 'Error de captura'], ['Idempotency-Key' => 'd-1'])
        ->assertOk()->assertJsonPath('data.estado', 'deshecha');

    expect(estadoMov($mov))->toBe(EstadoConciliacionMovimiento::Pendiente)
        ->and(PartidaConciliacion::query()->where('activa', true)->count())->toBe(0)
        ->and(DB::table('bitacoras_auditoria')->whereIn('accion', ['tesoreria.conciliacion.manual', 'tesoreria.conciliacion.deshecha'])->count())->toBe(2)
        ->and(DB::table('eventos_outbox')->where('tipo', 'tesoreria.conciliacion_deshecha')->count())->toBe(1);

    // Las partidas no se borran ni reactivan.
    expect(fn () => DB::table('partidas_conciliacion')->update(['activa' => true]))->toThrow(QueryException::class);
});

it('rechaza una conciliación manual descuadrada o de otra cuenta', function () {
    $r = remesaEnviada('500.00', null, '2026-04-01');
    $mov = movimiento('2026-04-01', '499.99');
    $ajeno = movimiento('2026-04-01', '500.00', null, null, $this->tesoreria);

    expect(fn () => $this->conciliador->conciliarManual([$mov->uuid], [['tipo' => 'remesa', 'uuid' => $r->uuid]], $this->usuario->id))
        ->toThrow(ErrorTesoreria::class, 'no es igual')
        ->and(fn () => $this->conciliador->conciliarManual([$ajeno->uuid], [['tipo' => 'remesa', 'uuid' => $r->uuid]], $this->usuario->id))
        ->toThrow(ErrorTesoreria::class, 'no afecta esta cuenta');
});

it('integra fuentes de otros dominios por etiqueta (pagos)', function () {
    $cuentaId = $this->cuenta->id;
    $fuente = new class($cuentaId) implements FuenteOperacionesConciliables
    {
        public function __construct(private int $cuentaId) {}

        public function tipos(): array
        {
            return ['pago'];
        }

        public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
        {
            if ($cuentaBancariaId === $this->cuentaId) {
                yield $this->pago();
            }
        }

        public function buscar(string $tipo, string $uuid): ?OperacionConciliable
        {
            return $uuid === $this->pago()->uuid ? $this->pago() : null;
        }

        private function pago(): OperacionConciliable
        {
            return new OperacionConciliable('pago', 15, '0190a8c0-0000-7000-8000-00000000c0de', $this->cuentaId, SentidoMovimiento::Abono, BigDecimal::of('1250.00'), CarbonImmutable::parse('2026-06-01'), '00010000000146');
        }
    };
    app()->instance('fuente_pagos_prueba', $fuente);
    app()->tag(['fuente_pagos_prueba'], FuenteOperacionesConciliables::ETIQUETA);
    $mov = movimiento('2026-06-02', '1250.00', null, '00010000000146');

    $this->postJson('/api/v1/tesoreria/conciliaciones/automatica', ['cuenta' => $this->cuenta->uuid])->assertOk()
        ->assertJsonPath('data.conciliaciones', 1);

    expect(estadoMov($mov))->toBe(EstadoConciliacionMovimiento::Conciliado)
        ->and($this->conciliador->conciliacionDeOperacion('pago', '0190a8c0-0000-7000-8000-00000000c0de'))->not->toBeNull();
    $this->getJson('/api/v1/tesoreria/conciliaciones?estado=conciliado')->assertOk()->assertJsonPath('data.0.partidas.1.operacion_tipo', 'pago');
});
