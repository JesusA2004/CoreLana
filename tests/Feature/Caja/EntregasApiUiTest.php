<?php

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * Brechas de la UI en Caja: autorización de destino del resguardo (depositar/trasladar),
 * coordinadoras seleccionables, nombres en entregas y efectivo por aplicar / continuidad.
 * Montos a mano: fondo 0 + cobro 500 = 500 entregados y recibidos en la bóveda.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = E::autorizador();
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->caja = E::caja(['fondo_fijo' => '0.00']);
    $this->cajero = User::factory()->create(['name' => 'Carla Cajera']);
    [$this->boveda, $this->coordinadora, $this->sesionBoveda] = E::boveda(Sucursal::query()->findOrFail($this->caja->sucursal_id), User::factory()->create(['name' => 'Coral Coordinadora']));
    $this->como = function (User $usuario) {
        app('auth')->forgetGuards();
        Sanctum::actingAs($usuario, ['*']);
    };
    $this->recibida = function (): EntregaEfectivo {
        $sesion = E::abrir($this->caja, $this->cajero);
        E::movimiento($sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '500.00');
        E::cerrar($sesion, $this->cajero, '500.00', null, $this->coordinadora);

        return EntregaEfectivo::query()->where('sesion_id', $sesion->id)->sole();
    };
});

it('depositar y trasladar exigen caja.resguardo.destinar y segregación: quien entregó no decide el destino', function () {
    $entrega = ($this->recibida)();
    $deposito = ['cuenta_contrapartida' => '1.1.02', 'cuenta_bancaria_uuid' => (string) Str::uuid7()];
    $destino = E::caja(['fondo_fijo' => '0.00']);

    // Sin permiso: 403 en ambas acciones y la entrega sigue en resguardo.
    ($this->como)($this->coordinadora);
    $this->autorizador->permisosDenegados = [Permisos::RESGUARDO_DESTINAR];
    $this->postJson("/api/v1/caja/entregas/{$entrega->uuid}/depositar", $deposito, ['Idempotency-Key' => 'dep-1'])->assertForbidden();
    $this->postJson("/api/v1/caja/entregas/{$entrega->uuid}/trasladar", ['caja_destino_uuid' => $destino->uuid], ['Idempotency-Key' => 'tra-1'])->assertForbidden();
    expect($entrega->fresh()->destino->value)->toBe('resguardo');

    // Con permiso pero siendo quien entregó el efectivo: 403 (segregación).
    $this->autorizador->permisosDenegados = [];
    ($this->como)($this->cajero);
    $this->postJson("/api/v1/caja/entregas/{$entrega->uuid}/depositar", $deposito, ['Idempotency-Key' => 'dep-2'])->assertForbidden();
    $this->postJson("/api/v1/caja/entregas/{$entrega->uuid}/trasladar", ['caja_destino_uuid' => $destino->uuid], ['Idempotency-Key' => 'tra-2'])->assertForbidden();

    // La coordinadora sí: el permiso se verifica en el ámbito de la bóveda con el monto recibido.
    ($this->como)($this->coordinadora);
    $this->autorizador->verificados = [];
    $this->postJson("/api/v1/caja/entregas/{$entrega->uuid}/depositar", $deposito, ['Idempotency-Key' => 'dep-3'])
        ->assertOk()->assertJsonPath('data.destino', 'deposito_bancario');
    $verificacion = collect($this->autorizador->verificados)->firstWhere('permiso', Permisos::RESGUARDO_DESTINAR);
    expect($verificacion['ambito']->cajaId)->toBe($this->boveda->id)
        ->and($verificacion['monto'])->toBe('500.00')
        ->and($verificacion['usuario'])->toBe($this->coordinadora->id);
});

it('la entrega muestra quién entregó y quién recibió por nombre, sin ids internos', function () {
    $entrega = ($this->recibida)();
    ($this->como)($this->coordinadora);

    $this->getJson("/api/v1/caja/entregas/{$entrega->uuid}")->assertOk()
        ->assertJsonPath('data.entregado_por_nombre', 'Carla Cajera')
        ->assertJsonPath('data.recibido_por_nombre', 'Coral Coordinadora')
        ->assertJsonPath('data.entregado_por_uuid', $this->cajero->uuid)
        ->assertJsonPath('data.caja_codigo', $this->caja->codigo)
        ->assertJsonMissingPath('data.id')->assertJsonMissingPath('data.entregado_por');
    $this->getJson('/api/v1/caja/entregas?estado=recibida')->assertOk()
        ->assertJsonPath('data.0.recibido_por_nombre', 'Coral Coordinadora')
        ->assertJsonPath('meta.siguiente', null)->assertJsonPath('meta.hay_mas', false)->assertJsonPath('siguiente', null);
});

it('coordinadoras seleccionables: con caja.entrega.recibir en el ámbito de la caja, sin uno mismo ni otras sucursales', function () {
    $sucursal = Sucursal::query()->findOrFail($this->caja->sucursal_id);
    $otraSucursal = Sucursal::factory()->create();
    asignarAmbito($this->coordinadora, $this->empresa, $sucursal);
    asignarAmbito($this->cajero, $this->empresa, $sucursal);
    $sinPermiso = User::factory()->create(['name' => 'Saúl Sinpermiso']);
    asignarAmbito($sinPermiso, $this->empresa, $sucursal);
    $lejana = User::factory()->create(['name' => 'Lorena Lejana']);
    asignarAmbito($lejana, $this->empresa, $otraSucursal);
    $this->autorizador->denegadosPorUsuario[$sinPermiso->id] = [Permisos::ENTREGA_RECIBIR];

    ($this->como)($this->cajero);
    $respuesta = $this->getJson("/api/v1/caja/cajas/{$this->caja->uuid}/coordinadoras")->assertOk();
    $nombres = collect($respuesta->json('data'))->pluck('nombre')->all();
    expect($nombres)->toBe(['Coral Coordinadora'])
        ->and($respuesta->json('data.0.uuid'))->toBe($this->coordinadora->uuid)
        ->and($respuesta->json('data.0.bovedas.0.uuid'))->toBe($this->boveda->uuid);

    // Sin cerrar ni registrar entregas en esa caja: 403.
    $this->autorizador->permisosDenegados = [Permisos::SESION_CERRAR, Permisos::ENTREGA_REGISTRAR];
    $this->getJson("/api/v1/caja/cajas/{$this->caja->uuid}/coordinadoras")->assertForbidden();
});

it('la caja expone efectivo por aplicar (continuidad) y la sesión su marca de continuidad', function () {
    $sesion = E::abrir($this->caja, $this->cajero);
    E::movimiento($sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '300.00');
    E::cerrar($sesion, $this->cajero, '300.00', null, $this->coordinadora, recibir: false);
    // Cobro de campo con la caja pendiente de entrega: entra a continuidad (120.00 + 80.00 = 200.00).
    foreach (['120.00', '80.00'] as $monto) {
        DB::transaction(fn () => app(ServicioCaja::class)->registrarMovimiento(new RegistroMovimientoCaja(
            $sesion->uuid, TipoMovimientoCaja::IngresoPago, $monto, MedioCaja::Efectivo, $this->cajero,
            origenTipo: 'pago', origenUuid: (string) Str::uuid7(),
        )));
    }
    ($this->como)($this->cajero);

    $caja = $this->getJson("/api/v1/caja/cajas/{$this->caja->uuid}")->assertOk()
        ->assertJsonPath('data.efectivo_por_aplicar', '200.00')->assertJsonPath('data.tiene_efectivo_por_aplicar', true);
    $continuidad = $caja->json('data.sesiones_continuidad_uuids.0');
    $this->getJson("/api/v1/caja/sesiones/{$continuidad}")->assertOk()
        ->assertJsonPath('data.es_continuidad', true)->assertJsonPath('data.sesion_origen_uuid', $sesion->uuid);
    $this->getJson("/api/v1/caja/sesiones/{$sesion->uuid}")->assertOk()->assertJsonPath('data.es_continuidad', false);
});
