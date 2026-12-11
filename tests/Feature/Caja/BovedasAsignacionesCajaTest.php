<?php

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioAsignacionesCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Dominios\Caja\Servicios\ServicioTransferenciasCaja;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->asignaciones = app(ServicioAsignacionesCaja::class);
    $this->caja = E::caja(['fondo_fijo' => '0.00']);
    $this->encargado = User::factory()->create();
});

it('una caja tiene un solo encargado vigente y el historial no se sobrescribe', function () {
    $a1 = E::asignar($this->caja, $this->encargado, RolAsignacionCaja::Encargado);
    $nuevo = User::factory()->create();
    $a2 = $this->asignaciones->asignar($this->caja->uuid, $nuevo, RolAsignacionCaja::Encargado, $this->encargado, 'Rotación');

    expect($a1->fresh()->vigente_hasta)->not->toBeNull()
        ->and($this->asignaciones->encargadoVigente($this->caja)->id)->toBe($a2->id)
        ->and(AsignacionCaja::query()->where('caja_id', $this->caja->id)->count())->toBe(2);

    // Índice único parcial: dos encargados vigentes son imposibles en la base.
    $error = E::errorBd(fn () => DB::table('asignaciones_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'caja_id' => $this->caja->id,
        'usuario_id' => User::factory()->create()->id, 'rol' => 'encargado', 'vigente_desde' => now(), 'asignado_por' => $nuevo->id, 'created_at' => now(),
    ]));
    expect($error)->toContain('asignaciones_caja');
    expect(E::errorBd(fn () => DB::table('asignaciones_caja')->where('id', $a1->id)->delete()))->not->toBeEmpty();
});

it('solo el encargado o un suplente abren la caja; el encargado no cambia con la caja abierta', function () {
    E::asignar($this->caja, $this->encargado, RolAsignacionCaja::Encargado);
    $suplente = User::factory()->create();
    E::asignar($this->caja, $suplente, RolAsignacionCaja::Suplente);
    $ajeno = User::factory()->create();

    expect(fn () => app(ServicioSesionesCaja::class)->abrir(new DatosAperturaSesion($this->caja->uuid, $ajeno, ConteoEfectivo::vacio())))
        ->toThrow(ErrorCaja::class, 'encargado vigente o un suplente');

    $sesion = E::abrir($this->caja, $suplente);
    expect(fn () => $this->asignaciones->asignar($this->caja->uuid, $ajeno, RolAsignacionCaja::Encargado, $this->encargado, 'Cambio'))
        ->toThrow(ErrorCaja::class, 'caja cerrada');
    expect(E::errorBd(fn () => DB::table('asignaciones_caja')->where('caja_id', $this->caja->id)->where('rol', 'encargado')->update(['vigente_hasta' => now()])))->not->toBeEmpty();

    E::cerrar($sesion, $suplente, '0.00');
    $this->asignaciones->asignar($this->caja->uuid, $ajeno, RolAsignacionCaja::Encargado, $this->encargado, 'Cambio');
    expect($this->asignaciones->encargadoVigente($this->caja)->usuario_id)->toBe($ajeno->id)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'caja.asignacion.asignar')->count())->toBe(3);
});

it('arqueo de bóveda exige dos personas (encargado + testigo)', function () {
    [$boveda, $coordinadora, $sesion] = E::boveda(fondo: '5000.00');
    $servicio = app(ServicioSesionesCaja::class);
    $testigo = User::factory()->create();

    expect(fn () => $servicio->arquear($sesion->uuid, $coordinadora, E::conteoDe('5000.00')))->toThrow(ErrorCaja::class, 'testigo');
    expect(fn () => $servicio->arquear($sesion->uuid, $coordinadora, E::conteoDe('5000.00'), $coordinadora))->toThrow(ErrorCaja::class, 'otra persona');
    $this->autorizador->denegadosPorUsuario[$testigo->id] = [Permisos::BOVEDA_ARQUEAR];
    expect(fn () => $servicio->arquear($sesion->uuid, $coordinadora, E::conteoDe('5000.00'), $testigo))->toThrow(AuthorizationException::class);
    $this->autorizador->denegadosPorUsuario = [];

    $arqueo = $servicio->arquear($sesion->uuid, $coordinadora, E::conteoDe('5000.00'), $testigo);
    expect((string) $arqueo->efectivo_contado)->toBe('5000.00')
        ->and($boveda->esBoveda())->toBeTrue();
});

it('traspaso bóveda → caja cuadra saldos y la entrega de cierre aterriza en la bóveda de la coordinadora', function () {
    [$boveda, $coordinadora, $sesionBoveda] = E::boveda(fondo: '10000.00');
    $cajaSesion = E::abrir($this->caja, $this->encargado);
    $servicioCaja = app(ServicioCaja::class);

    $t = DB::transaction(fn () => app(ServicioTransferenciasCaja::class)->enviar($sesionBoveda->uuid, $this->caja->uuid, BigDecimal::of('2500.00'), $coordinadora, 'Dotación'));
    app(ServicioTransferenciasCaja::class)->recibir($t->uuid, $this->encargado);
    expect((string) $servicioCaja->saldoEfectivo($sesionBoveda))->toBe('7500.00')
        ->and((string) $servicioCaja->saldoEfectivo($cajaSesion))->toBe('2500.00');

    E::movimiento($cajaSesion, $this->encargado, TipoMovimientoCaja::IngresoPago, '300.00');
    E::cerrar($cajaSesion, $this->encargado, '2800.00', null, $coordinadora);
    $entrega = EntregaEfectivo::query()->where('sesion_id', $cajaSesion->id)->sole();

    expect($entrega->caja_resguardo_id)->toBe($boveda->id)
        ->and((string) $servicioCaja->saldoEfectivo($sesionBoveda))->toBe('10300.00') // 7,500 + 2,800
        ->and((string) $servicioCaja->saldoEfectivo($cajaSesion))->toBe('0.00');
});

it('alerta cuando el resguardo de la bóveda excede su límite (limite_efectivo)', function () {
    [$boveda, $coordinadora, $sesionBoveda] = E::boveda(atributos: ['limite_efectivo' => '1000.00']);
    $sesion = E::abrir($this->caja, $this->encargado);
    E::movimiento($sesion, $this->encargado, TipoMovimientoCaja::IngresoPago, '1500.00');
    E::cerrar($sesion, $this->encargado, '1500.00', null, $coordinadora);

    $entrada = MovimientoCaja::query()->where('sesion_id', $sesionBoveda->id)->where('tipo', 'entrega_entrada')->sole();
    expect((bool) ($entrada->metadatos['alerta_limite_efectivo'] ?? false))->toBeTrue();

    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    Sanctum::actingAs($coordinadora, ['*']);
    $this->getJson('/api/v1/caja/bovedas')->assertOk()
        ->assertJsonPath('data.0.uuid', $boveda->uuid)->assertJsonPath('data.0.saldo_efectivo', '1500.00')->assertJsonPath('data.0.excede_limite', true);
});
