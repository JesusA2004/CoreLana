<?php

use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * El efectivo es por persona: solo quien tiene caja.efectivo.operar maneja efectivo, en SU caja.
 * Un gestor volante que cubre la ruta de otro gestor cobra en su propia caja (con ruta/cobertura).
 */
beforeEach(function () {
    E::empresa();
    $this->autorizador = E::autorizador();
    $this->servicio = app(ServicioCaja::class);
});

it('sin caja.efectivo.operar no se registra efectivo y el usuario no necesita caja', function () {
    $analista = User::factory()->create();
    $this->autorizador->denegadosPorUsuario[$analista->id] = [Permisos::EFECTIVO_OPERAR];

    expect($this->servicio->cajaOperativaDe($analista))->toBeNull();

    $caja = E::caja();
    E::asignar($caja, $analista);
    expect(fn () => E::abrir($caja, $analista))->toThrow(AuthorizationException::class);

    // Y en una sesión ajena tampoco puede registrar efectivo aunque opere otras sesiones.
    $cajero = User::factory()->create();
    $sesion = E::abrir(E::caja(), $cajero);
    expect(fn () => E::movimiento($sesion, $analista, TipoMovimientoCaja::IngresoPago, '10.00'))->toThrow(AuthorizationException::class);
    expect(MovimientoCaja::query()->where('sesion_id', $sesion->id)->where('tipo', 'ingreso_pago')->count())->toBe(0);
});

it('el cobro del gestor volante entra a SU caja con ruta y cobertura; la del gestor fijo no cambia', function () {
    $fijo = User::factory()->create();
    $volante = User::factory()->create();
    $cajaFijo = E::caja(['modalidad' => 'movil']);
    $cajaVolante = E::caja(['modalidad' => 'movil']);
    E::asignar($cajaFijo, $fijo, RolAsignacionCaja::Encargado);
    E::asignar($cajaVolante, $volante, RolAsignacionCaja::Encargado);
    $sesionFijo = E::abrir($cajaFijo, $fijo);
    $sesionVolante = E::abrir($cajaVolante, $volante);

    expect($this->servicio->cajaOperativaDe($volante)->id)->toBe($cajaVolante->id)
        ->and($this->servicio->cajaOperativaDe($fijo)->id)->toBe($cajaFijo->id)
        ->and($this->servicio->cajaDeRuta(999))->toBeNull(); // rutas.caja_id aún no existe (dominio Rutas)

    // El volante cubre la ruta 77 del gestor fijo (cobertura 12).
    $mov = E::movimiento($sesionVolante, $volante, TipoMovimientoCaja::IngresoPago, '450.00', MedioCaja::Efectivo, ['rutaId' => 77, 'coberturaId' => 12]);

    expect($mov->sesion_id)->toBe($sesionVolante->id)
        ->and($mov->ruta_id)->toBe(77)
        ->and($mov->cobertura_id)->toBe(12)
        ->and((string) $this->servicio->saldoEfectivo($sesionVolante))->toBe('450.00')
        ->and((string) $this->servicio->saldoEfectivo($sesionFijo))->toBe('0.00');
});

it('cajaOperativaDe prefiere la caja donde el usuario es encargado y excluye bóvedas', function () {
    $usuario = User::factory()->create();
    E::boveda(null, $usuario);
    $suplencia = E::caja();
    E::asignar($suplencia, User::factory()->create(), RolAsignacionCaja::Encargado);
    E::asignar($suplencia, $usuario, RolAsignacionCaja::Suplente);
    expect($this->servicio->cajaOperativaDe($usuario)->id)->toBe($suplencia->id);

    $propia = E::caja();
    E::asignar($propia, $usuario, RolAsignacionCaja::Encargado);
    expect($this->servicio->cajaOperativaDe($usuario)->id)->toBe($propia->id);
});
