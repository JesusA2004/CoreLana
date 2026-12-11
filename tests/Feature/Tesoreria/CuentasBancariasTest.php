<?php

use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Permisos;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    $this->banco = bancoPrueba('032', 'IXE');
});

function cuerpoCuenta(array $extra = []): array
{
    return array_merge([
        'banco' => test()->banco->uuid,
        'alias' => 'Concentradora principal',
        'titular' => 'Financiera Ejemplo SA de CV',
        'numero_cuenta' => '0001183597',
        'clabe' => CLABE_IXE,
        'tipo' => 'concentradora',
    ], $extra);
}

it('da de alta una cuenta con número y CLABE cifrados, hash y últimos 4, sin texto plano en la BD', function () {
    $respuesta = $this->postJson('/api/v1/tesoreria/cuentas-bancarias', cuerpoCuenta())->assertCreated();

    expect($respuesta->json('data.clabe'))->toBe('**************9719')
        ->and($respuesta->json('data.numero_cuenta'))->toBe('******3597')
        ->and($respuesta->json('data.datos_completos'))->toBeFalse()
        ->and($respuesta->json('data'))->not->toHaveKey('id');

    $fila = (array) DB::table('cuentas_bancarias')->first();
    $todo = json_encode($fila);
    expect($todo)->not->toContain(CLABE_IXE)
        ->and($todo)->not->toContain('0001183597')
        ->and($fila['clabe_ultimos4'])->toBe('9719')
        ->and($fila['numero_cuenta_ultimos4'])->toBe('3597')
        ->and(strlen($fila['clabe_hash']))->toBe(64)
        ->and(CuentaBancaria::query()->firstOrFail()->clabe_cifrada)->toBe(CLABE_IXE);

    // Auditoría enmascarada: nunca la CLABE completa.
    $auditoria = DB::table('bitacoras_auditoria')->where('accion', 'tesoreria.cuenta_bancaria.creada')->value('valores_despues');
    expect($auditoria)->not->toContain(CLABE_IXE)->and($auditoria)->toContain('9719');
});

it('muestra la CLABE completa solo con permiso ver_completa y audita la consulta', function () {
    $cuenta = cuentaPrueba();

    $this->getJson("/api/v1/tesoreria/cuentas-bancarias/{$cuenta->uuid}?completa=1")
        ->assertOk()->assertJsonPath('data.clabe', CLABE_IXE)->assertJsonPath('data.datos_completos', true);
    expect(DB::table('bitacoras_auditoria')->where('accion', 'tesoreria.datos_bancarios.consultados')->count())->toBe(1);

    $this->autorizador->denegados = [Permisos::CUENTA_VER_COMPLETA];
    $this->getJson("/api/v1/tesoreria/cuentas-bancarias/{$cuenta->uuid}?completa=1")
        ->assertOk()->assertJsonPath('data.clabe', '**************9719')->assertJsonPath('data.datos_completos', false);
});

it('rechaza CLABE con dígito de control inválido o de otro banco', function () {
    $this->postJson('/api/v1/tesoreria/cuentas-bancarias', cuerpoCuenta(['clabe' => '032180000118359718']))
        ->assertUnprocessable()->assertJsonPath('codigo', 'tesoreria.clabe_invalida');
    $this->postJson('/api/v1/tesoreria/cuentas-bancarias', cuerpoCuenta(['clabe' => CLABE_BBVA]))
        ->assertUnprocessable()->assertJsonPath('codigo', 'tesoreria.clabe_banco_distinto');

    expect(CuentaBancaria::query()->count())->toBe(0);
});

it('impide CLABE duplicada en la empresa', function () {
    cuentaPrueba();
    $this->postJson('/api/v1/tesoreria/cuentas-bancarias', cuerpoCuenta(['alias' => 'Otra', 'numero_cuenta' => '99998888']))
        ->assertStatus(409)->assertJsonPath('codigo', 'tesoreria.cuenta_duplicada');
});

it('guarda credenciales de integración cifradas y rechaza contraseñas de banca en línea', function () {
    $cuenta = cuentaPrueba();

    $this->putJson("/api/v1/tesoreria/cuentas-bancarias/{$cuenta->uuid}/integracion", ['credenciales' => ['usuario_banca' => 'x', 'password' => 'secreto']])
        ->assertUnprocessable()->assertJsonPath('codigo', 'tesoreria.credencial_prohibida');

    $this->putJson("/api/v1/tesoreria/cuentas-bancarias/{$cuenta->uuid}/integracion", ['credenciales' => ['api_key' => 'ak_live_123456']])
        ->assertOk()->assertJsonPath('integracion_configurada', true);

    expect(DB::table('cuentas_bancarias')->value('credenciales_integracion_cifradas'))->not->toContain('ak_live_123456')
        ->and($cuenta->fresh()->credenciales_integracion_cifradas)->toBe(['api_key' => 'ak_live_123456']);
});

it('instala el catálogo de bancos de forma idempotente', function () {
    $this->postJson('/api/v1/tesoreria/bancos/instalar-catalogo')->assertOk();
    $segunda = $this->postJson('/api/v1/tesoreria/bancos/instalar-catalogo')->assertOk();

    expect($segunda->json('agregados'))->toBe(0)
        ->and(collect($this->getJson('/api/v1/tesoreria/bancos')->json('data'))->pluck('clave_banxico'))->toContain('012', '072', '032');
});
