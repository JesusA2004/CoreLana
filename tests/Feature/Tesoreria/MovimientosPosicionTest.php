<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ServicioMovimientos;
use App\Dominios\Tesoreria\Servicios\ServicioPosicionEfectivo;
use App\Dominios\Tesoreria\Servicios\ServicioTraslados;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    $this->cuenta = cuentaPrueba(['saldo_apertura' => '1000.00', 'fecha_apertura' => '2026-01-01']);
});

it('los movimientos bancarios son inmutables (sin UPDATE ni DELETE) y se corrigen con reverso', function () {
    $mov = app(ServicioMovimientos::class)->registrar($this->cuenta, ['fecha_operacion' => '2026-03-01', 'abono' => '250.00', 'concepto' => 'Depósito']);

    // Dentro de un savepoint para no abortar la transacción de la prueba.
    expect(fn () => DB::transaction(fn () => DB::table('movimientos_bancarios')->where('id', $mov->id)->update(['abono' => '1.00'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('movimientos_bancarios')->where('id', $mov->id)->delete()))->toThrow(QueryException::class);

    $this->postJson("/api/v1/tesoreria/movimientos/{$mov->uuid}/reversar", ['motivo' => 'Captura duplicada'], ['Idempotency-Key' => 'rev-1'])
        ->assertCreated()->assertJsonPath('data.cargo', '250.00');
    $this->postJson("/api/v1/tesoreria/movimientos/{$mov->uuid}/reversar", ['motivo' => 'otra vez'], ['Idempotency-Key' => 'rev-2'])
        ->assertStatus(409);

    expect(MovimientoBancario::query()->count())->toBe(2)
        ->and((string) app(ServicioPosicionEfectivo::class)->saldoCuenta($this->cuenta))->toBe('1000.00');
});

it('deriva el saldo de los movimientos (nunca almacenado) y calcula posición y fondos en tránsito', function () {
    $servicio = app(ServicioMovimientos::class);
    $servicio->registrar($this->cuenta, ['fecha_operacion' => '2026-03-01', 'abono' => '5000.00', 'concepto' => 'Depósito']);
    $servicio->registrar($this->cuenta, ['fecha_operacion' => '2026-03-02', 'cargo' => '1200.50', 'concepto' => 'Pago']);
    // 1,000.00 + 5,000.00 − 1,200.50 = 4,799.50

    $aprobador = User::factory()->create();
    $traslados = app(ServicioTraslados::class);
    $f = $traslados->solicitarFondeo(['cuenta_origen' => $this->cuenta->uuid, 'destino_tipo' => 'sucursal', 'sucursal' => Sucursal::factory()->create()->uuid, 'monto' => '800.00', 'medio' => 'efectivo'], $this->usuario);
    $traslados->autorizar($f, $aprobador);
    $traslados->solicitarFondeo(['cuenta_origen' => $this->cuenta->uuid, 'destino_tipo' => 'sucursal', 'sucursal' => Sucursal::factory()->create()->uuid, 'monto' => '300.00', 'medio' => 'efectivo'], $this->usuario);
    $enviado = $traslados->solicitarFondeo(['cuenta_origen' => $this->cuenta->uuid, 'destino_tipo' => 'sucursal', 'sucursal' => Sucursal::factory()->create()->uuid, 'monto' => '150.00', 'medio' => 'efectivo'], $this->usuario);
    $traslados->autorizar($enviado, $aprobador);
    $traslados->enviar($enviado, $aprobador);

    $respuesta = $this->getJson('/api/v1/tesoreria/posicion')->assertOk();
    $fila = collect($respuesta->json('data.cuentas'))->firstWhere('cuenta_bancaria_uuid', $this->cuenta->uuid);

    // Comprometido = fondeos autorizados aún no enviados: 800.00 (el solicitado de 300 aún no compromete).
    expect($fila['saldo'])->toBe('4799.50')
        ->and($fila['comprometido'])->toBe('800.00')
        ->and($fila['disponible'])->toBe('3999.50')
        ->and($respuesta->json('data.en_transito.total'))->toBe('150.00')
        ->and(DB::getSchemaBuilder()->hasColumn('cuentas_bancarias', 'saldo'))->toBeFalse();

    $this->getJson('/api/v1/tesoreria/cuentas-bancarias/'.$this->cuenta->uuid.'/saldo?al=2026-03-01')->assertOk()->assertJsonPath('data.saldo', '6000.00');
    $this->getJson('/api/v1/tesoreria/flujo?desde=2026-01-01&hasta=2026-12-31')->assertOk()->assertJsonStructure(['data' => ['moneda', 'saldo_inicial', 'fuentes', 'dias']]);
});

it('rechaza montos float en movimientos manuales', function () {
    $this->postJson('/api/v1/tesoreria/movimientos', ['cuenta' => $this->cuenta->uuid, 'fecha_operacion' => '2026-03-01', 'abono' => 10.5, 'concepto' => 'x'], ['Idempotency-Key' => 'm-f'])
        ->assertUnprocessable();
    expect(MovimientoBancario::query()->count())->toBe(0);
});

it('niega cada acción sin su permiso', function (string $metodo, string $ruta, string $permiso) {
    $this->autorizador->denegados = [$permiso];
    $ruta = str_replace('{cuenta}', $this->cuenta->uuid, $ruta);

    $this->json($metodo, $ruta, [], ['Idempotency-Key' => 'k-'.md5($ruta)])->assertForbidden();
})->with([
    ['GET', '/api/v1/tesoreria/cuentas-bancarias', Permisos::CUENTA_VER],
    ['GET', '/api/v1/tesoreria/movimientos', Permisos::MOVIMIENTO_VER],
    ['GET', '/api/v1/tesoreria/posicion', Permisos::POSICION_VER],
    ['GET', '/api/v1/tesoreria/flujo', Permisos::FLUJO_VER],
    ['GET', '/api/v1/tesoreria/cuenta-deposito', Permisos::CUENTA_DEPOSITO_VER],
    ['POST', '/api/v1/tesoreria/conciliaciones/automatica', Permisos::CONCILIACION_EJECUTAR],
    ['GET', '/api/v1/tesoreria/fondeos', 'tesoreria.fondeo.ver'],
    ['PATCH', '/api/v1/tesoreria/configuracion', Permisos::CONFIGURACION_EDITAR],
    ['POST', '/api/v1/tesoreria/bancos/instalar-catalogo', Permisos::BANCO_CREAR],
]);

it('aísla los datos por empresa', function () {
    $ajena = Empresa::factory()->create();
    $cuentaAjena = app(ContextoEmpresa::class)->ejecutarEn($ajena->id, fn () => cuentaPrueba(['alias' => 'Ajena']));

    // Misma CLABE permitida en otra empresa (hash con sal por empresa).
    expect($cuentaAjena->clabe_hash)->not->toBe($this->cuenta->clabe_hash);

    $this->getJson("/api/v1/tesoreria/cuentas-bancarias/{$cuentaAjena->uuid}")->assertNotFound();
    $this->postJson('/api/v1/tesoreria/movimientos', ['cuenta' => $cuentaAjena->uuid, 'abono' => '1.00', 'concepto' => 'x'], ['Idempotency-Key' => 'aj-1'])
        ->assertNotFound();
    expect(collect($this->getJson('/api/v1/tesoreria/cuentas-bancarias')->json('data'))->pluck('uuid')->all())->toBe([$this->cuenta->uuid])
        ->and(CuentaBancaria::query()->count())->toBe(1);
});
