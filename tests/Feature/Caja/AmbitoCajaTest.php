<?php

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Caja\Soporte\AutorizadorFalsoCaja;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * Ámbito con el autorizador REAL (AutorizadorCoreLana + ResolutorAmbito) y la pila HTTP completa
 * (token Sanctum ligado a empresa → EstablecerContextoEmpresa).
 */
beforeEach(function () {
    sincronizarPermisos();
    $this->empresa = E::empresa();
    $this->sucursalA = Sucursal::factory()->create();
    $this->sucursalB = Sucursal::factory()->create();
    $this->cajaA = Caja::factory()->enSucursal($this->sucursalA)->create();
    $this->cajaB = Caja::factory()->enSucursal($this->sucursalB)->create();

    $this->permisosCajero = [Permisos::SESION_ABRIR, Permisos::SESION_VER, Permisos::INGRESO_REGISTRAR, Permisos::CAJA_VER, Permisos::SESION_CERRAR, Permisos::MOVIMIENTO_VER, Permisos::DENOMINACION_VER, Permisos::HISTORIAL_VER, Permisos::EFECTIVO_OPERAR];
    $this->cajeroA = usuarioConPermisos($this->empresa, $this->permisosCajero, $this->sucursalA);
    // Asignado también a B: el rechazo en B se debe al ámbito, no a la falta de asignación.
    E::asignar($this->cajaA, $this->cajeroA);
    E::asignar($this->cajaB, $this->cajeroA);
    $this->conteo = fn (string $monto) => array_map(fn (array $r) => ['tipo' => $r['tipo']->value, 'valor' => (string) $r['valor'], 'cantidad' => $r['cantidad']], E::conteoDe($monto)->renglones);
});

it('un cajero con ámbito en la sucursal A opera cajas de A y no puede operar ni ver cajas de B', function () {
    $h = encabezadosApi($this->cajeroA, $this->empresa);

    $this->withHeaders($h + ['Idempotency-Key' => 'a-1'])
        ->postJson("/api/v1/caja/cajas/{$this->cajaA->uuid}/sesiones", ['conteo' => ($this->conteo)('0.00')])
        ->assertCreated();

    $this->withHeaders($h + ['Idempotency-Key' => 'b-1'])
        ->postJson("/api/v1/caja/cajas/{$this->cajaB->uuid}/sesiones", ['conteo' => ($this->conteo)('0.00')])
        ->assertForbidden();
    $this->withHeaders($h)->getJson("/api/v1/caja/cajas/{$this->cajaB->uuid}")->assertForbidden();

    $listado = $this->withHeaders($h)->getJson('/api/v1/caja/cajas')->assertOk()->json('data');
    expect(collect($listado)->pluck('uuid')->all())->toBe([$this->cajaA->uuid]);

    $this->withHeaders($h)->getJson("/api/v1/caja/denominaciones?caja_uuid={$this->cajaB->uuid}")->assertForbidden();
    $this->withHeaders($h)->getJson('/api/v1/caja/denominaciones')->assertForbidden();
    $this->withHeaders($h)->getJson("/api/v1/caja/denominaciones?caja_uuid={$this->cajaA->uuid}")->assertOk();
    $this->withHeaders($h)->getJson("/api/v1/caja/sesiones?caja_uuid={$this->cajaA->uuid}")->assertOk()->assertJsonCount(1, 'data');
    $this->withHeaders($h)->getJson("/api/v1/caja/sesiones?caja_uuid={$this->cajaB->uuid}")->assertForbidden();
});

it('un cajero de A no registra movimientos en una sesión abierta en una caja de B', function () {
    $cajeroB = usuarioConPermisos($this->empresa, $this->permisosCajero, $this->sucursalB);
    $sesionB = enEmpresa($this->empresa, fn () => E::abrir($this->cajaB, $cajeroB));
    olvidarAutenticacion();

    $this->withHeaders(encabezadosApi($this->cajeroA, $this->empresa) + ['Idempotency-Key' => 'i-1'])
        ->postJson("/api/v1/caja/sesiones/{$sesionB->uuid}/ingresos", ['monto' => '10.00', 'concepto' => 'Intento', 'cuenta_contrapartida' => '4.3.02'])
        ->assertForbidden();

    expect(MovimientoCaja::query()->withoutGlobalScopes()->where('sesion_id', $sesionB->id)->count())->toBe(0);
});

it('el servicio de dominio también valida el ámbito al registrar desde otros dominios', function () {
    $cajeroB = usuarioConPermisos($this->empresa, $this->permisosCajero, $this->sucursalB);
    $sesionB = E::abrir($this->cajaB, $cajeroB);
    $permisivo = app(Autorizador::class);
    expect($permisivo)->not->toBeInstanceOf(AutorizadorFalsoCaja::class);

    // Un cajero de A intentando operar la sesión de B (aun con operar_otras en su rol de A) es rechazado.
    $intruso = usuarioConPermisos($this->empresa, [...$this->permisosCajero, Permisos::SESION_OPERAR_OTRAS], $this->sucursalA);
    expect(fn () => E::movimiento($sesionB, $intruso, TipoMovimientoCaja::IngresoPago, '5.00'))
        ->toThrow(AuthorizationException::class);

    expect((string) app(ServicioCaja::class)->saldoEfectivo($sesionB))->toBe('0.00');
});

it('la otra empresa no ve las cajas aunque tenga todos los permisos de caja', function () {
    $otra = Empresa::factory()->create();
    $todos = array_keys(Permisos::definiciones());
    $adminOtra = usuarioConPermisos($otra, $todos);
    olvidarAutenticacion();

    $this->withHeaders(encabezadosApi($adminOtra, $otra))->getJson("/api/v1/caja/cajas/{$this->cajaA->uuid}")->assertNotFound();
    $this->withHeaders(encabezadosApi($adminOtra, $otra))->getJson('/api/v1/caja/cajas')->assertOk()->assertJsonCount(0, 'data');
    expect(app(ContextoEmpresa::class)->id())->not->toBeNull();
    expect(DB::table('cajas')->where('empresa_id', $otra->id)->count())->toBe(0);
});
