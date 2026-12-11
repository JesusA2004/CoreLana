<?php

use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;
use App\Dominios\Tesoreria\Modelos\CuentaDepositoCliente;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasDeposito;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    $this->region = Region::factory()->create();
    $this->sucursal = Sucursal::factory()->create(['region_id' => $this->region->id]);
    $this->otraSucursal = Sucursal::factory()->create();
    $this->producto = ProductoCrediticio::factory()->create();
    $this->cuentaA = cuentaPrueba(['alias' => 'A']);
    $this->cuentaB = cuentaPrueba(['alias' => 'B'], CLABE_BBVA, '012');
    $this->cuentaC = cuentaPrueba(['alias' => 'C'], CLABE_BANAMEX, '002');
    $this->cuentaD = cuentaPrueba(['alias' => 'D'], null);
    $this->cuentaE = cuentaPrueba(['alias' => 'E'], null);
    $this->servicio = app(ServicioCuentasDeposito::class);
    $this->resolutor = app(ResolutorCuentaDeposito::class);
});

function configurarDeposito(string $cuentaUuid, array $ambito = [], array $extra = []): CuentaDepositoCliente
{
    return test()->servicio->configurar(array_merge(['cuenta_bancaria' => $cuentaUuid], $ambito, $extra), test()->usuario->id);
}

it('resuelve la configuración más específica: producto+sucursal > sucursal > producto > región > empresa', function () {
    configurarDeposito($this->cuentaA->uuid);
    configurarDeposito($this->cuentaB->uuid, ['region' => $this->region->uuid]);
    configurarDeposito($this->cuentaC->uuid, ['producto' => $this->producto->uuid]);
    configurarDeposito($this->cuentaD->uuid, ['sucursal' => $this->sucursal->uuid]);
    configurarDeposito($this->cuentaE->uuid, ['sucursal' => $this->sucursal->uuid, 'producto' => $this->producto->uuid]);

    $r = fn (?int $s, ?int $p) => $this->resolutor->paraContexto($s, $p)?->cuentaBancariaUuid;

    expect($r($this->sucursal->id, $this->producto->id))->toBe($this->cuentaE->uuid)
        ->and($r($this->sucursal->id, null))->toBe($this->cuentaD->uuid)
        ->and($r($this->otraSucursal->id, $this->producto->id))->toBe($this->cuentaC->uuid)
        ->and($r($this->otraSucursal->id, null))->toBe($this->cuentaA->uuid)
        ->and($r(null, null))->toBe($this->cuentaA->uuid);

    // La región aplica a sucursales de esa región sin configuración propia.
    $hermana = Sucursal::factory()->create(['region_id' => $this->region->id]);
    expect($r($hermana->id, null))->toBe($this->cuentaB->uuid);
});

it('refleja de inmediato un cambio de cuenta y conserva el historial sin sobrescribir', function () {
    $v1 = configurarDeposito($this->cuentaA->uuid);
    expect($this->resolutor->paraContexto(null, null)?->cuentaBancariaUuid)->toBe($this->cuentaA->uuid);

    $v2 = configurarDeposito($this->cuentaB->uuid);

    expect($this->resolutor->paraContexto(null, null)?->cuentaBancariaUuid)->toBe($this->cuentaB->uuid);
    $v1->refresh();
    expect($v1->vigente_hasta)->not->toBeNull()
        ->and($v1->reemplazada_por_id)->toBe($v2->id)
        ->and($v1->cuenta_bancaria_id)->toBe($this->cuentaA->id)
        ->and(CuentaDepositoCliente::query()->count())->toBe(2);

    // La API (sin caché) también ve la nueva cuenta al instante.
    $this->getJson('/api/v1/tesoreria/cuenta-deposito')->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.cuenta_bancaria_uuid', $this->cuentaB->uuid)
        ->assertJsonPath('data.clabe', '**************7899');

    // El historial no se edita ni se borra (trigger).
    expect(fn () => DB::table('cuentas_deposito_clientes')->where('id', $v1->id)->update(['beneficiario' => 'otro']))->toThrow(QueryException::class);
});

it('respeta la vigencia: una versión futura aplica solo desde su inicio', function () {
    configurarDeposito($this->cuentaA->uuid);
    $inicio = CarbonImmutable::now()->addDays(3);
    configurarDeposito($this->cuentaB->uuid, [], ['vigente_desde' => $inicio->toIso8601String()]);

    expect($this->resolutor->paraContexto(null, null)?->cuentaBancariaUuid)->toBe($this->cuentaA->uuid)
        ->and($this->resolutor->paraContexto(null, null, $inicio->subSecond())?->cuentaBancariaUuid)->toBe($this->cuentaA->uuid)
        ->and($this->resolutor->paraContexto(null, null, $inicio)?->cuentaBancariaUuid)->toBe($this->cuentaB->uuid);
});

it('excluye cuentas inactivas y configuraciones cerradas', function () {
    $config = configurarDeposito($this->cuentaA->uuid, ['sucursal' => $this->sucursal->uuid]);
    configurarDeposito($this->cuentaB->uuid);

    $this->cuentaA->update(['estado' => 'inactiva']);
    expect($this->resolutor->paraContexto($this->sucursal->id, null)?->cuentaBancariaUuid)->toBe($this->cuentaB->uuid);

    $this->cuentaA->update(['estado' => 'activa']);
    $this->postJson("/api/v1/tesoreria/cuentas-deposito/{$config->uuid}/cerrar", ['motivo' => 'Cambio de banco'])->assertOk();
    expect($this->resolutor->paraContexto($this->sucursal->id, null)?->cuentaBancariaUuid)->toBe($this->cuentaB->uuid);
});

it('resuelve por crédito con su referencia de pago mediante el puerto de Créditos', function () {
    configurarDeposito($this->cuentaD->uuid, ['sucursal' => $this->sucursal->uuid], ['instrucciones' => 'Transfiera con su referencia', 'beneficiario' => 'Financiera Ejemplo']);
    $sucursalId = $this->sucursal->id;
    app()->instance(ContextoCreditoDeposito::class, new class($sucursalId) implements ContextoCreditoDeposito
    {
        public function __construct(private int $sucursalId) {}

        public function contexto(int $creditoId): ?array
        {
            return $creditoId === 77 ? ['sucursal_id' => $this->sucursalId, 'producto_id' => null, 'credito_uuid' => null] : null;
        }
    });
    $referencia = app(GeneradorReferenciaPago::class)->generar('credito', 77);

    $resuelta = app(ResolutorCuentaDeposito::class)->paraCredito(77);

    expect($resuelta?->cuentaBancariaUuid)->toBe($this->cuentaD->uuid)
        ->and($resuelta?->referenciaPago)->toBe($referencia->referencia)
        ->and($resuelta?->aArreglo(true)['beneficiario'])->toBe('Financiera Ejemplo')
        ->and($resuelta?->aArreglo(false)['numero_cuenta'])->toStartWith('***');
});

it('versiona por API y lista el historial', function () {
    $this->postJson('/api/v1/tesoreria/cuentas-deposito', ['cuenta_bancaria' => $this->cuentaA->uuid, 'sucursal' => $this->sucursal->uuid])->assertCreated()
        ->assertJsonPath('data.alcance', 'sucursal');
    $this->postJson('/api/v1/tesoreria/cuentas-deposito', ['cuenta_bancaria' => $this->cuentaB->uuid, 'sucursal' => $this->sucursal->uuid])->assertCreated();

    $lista = $this->getJson('/api/v1/tesoreria/cuentas-deposito')->assertOk()->json('data');
    expect($lista)->toHaveCount(2)
        ->and(collect($lista)->where('vigente', true)->pluck('cuenta_bancaria_uuid')->all())->toBe([$this->cuentaB->uuid]);

    $this->getJson("/api/v1/tesoreria/cuenta-deposito?sucursal={$this->sucursal->uuid}")->assertOk()
        ->assertJsonPath('data.cuenta_bancaria_uuid', $this->cuentaB->uuid);
    $this->getJson("/api/v1/tesoreria/cuenta-deposito?sucursal={$this->otraSucursal->uuid}")->assertNotFound()
        ->assertJsonPath('codigo', 'tesoreria.sin_cuenta_deposito');
});
