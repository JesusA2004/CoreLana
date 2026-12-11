<?php

use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\ReferenciaPago;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    ConfiguracionTesoreria::query()->create(['prefijo_referencia' => '0001', 'longitud_secuencia_referencia' => 8]);
    $this->generador = app(GeneradorReferenciaPago::class);
});

it('genera la referencia prefijo + secuencia + MOD 97-10 calculada a mano', function () {
    $ref = $this->generador->generar('credito', 501, null, $this->usuario->id);

    // 0001 + 00000001 + 46 (ver tests/Unit/Tesoreria/DigitoVerificadorMod97Test.php)
    expect($ref->referencia)->toBe('00010000000146')
        ->and($ref->vigente)->toBeTrue()
        ->and($this->generador->esValida('00010000000146'))->toBeTrue();
});

it('es determinista por crédito y única entre créditos', function () {
    $a = $this->generador->generar('credito', 501);
    $otraVez = $this->generador->generar('credito', 501);
    $b = $this->generador->generar('credito', 502);

    expect($otraVez->id)->toBe($a->id)
        ->and($b->referencia)->not->toBe($a->referencia)
        ->and(ReferenciaPago::query()->count())->toBe(2);

    expect(fn () => DB::table('referencias_pago')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'referenciable_tipo' => 'credito',
        'referenciable_id' => 999, 'referencia' => $a->referencia, 'vigente' => true,
    ]))->toThrow(QueryException::class);
});

it('rechaza referencias alteradas o de otro prefijo', function () {
    $ref = $this->generador->generar('credito', 501)->referencia;
    $alterada = substr($ref, 0, 5).((((int) $ref[5]) + 1) % 10).substr($ref, 6);

    expect($this->generador->esValida($alterada))->toBeFalse()
        ->and($this->generador->esValida('99990000000146'))->toBeFalse()
        ->and($this->generador->esValida('ABC'))->toBeFalse();
});

it('valida por API y solo revela el registro con permiso de consulta', function () {
    $ref = $this->generador->generar('credito', 501, '0190a8c0-0000-7000-8000-000000000001')->referencia;

    $this->postJson('/api/v1/tesoreria/referencias-pago/validar', ['referencia' => $ref])->assertOk()
        ->assertJsonPath('data.valida', true)->assertJsonPath('data.registrada', true)
        ->assertJsonPath('data.referenciable_uuid', '0190a8c0-0000-7000-8000-000000000001');

    $this->autorizador->denegados = [Permisos::REFERENCIA_VER];
    $respuesta = $this->postJson('/api/v1/tesoreria/referencias-pago/validar', ['referencia' => '00010000000147'])->assertOk();
    expect($respuesta->json('data'))->toBe(['referencia' => '00010000000147', 'valida' => false]);
});

it('revoca una referencia y genera otra nueva para el mismo crédito', function () {
    $a = $this->generador->generar('credito', 501);
    $this->generador->revocar($a);
    $b = $this->generador->generar('credito', 501);

    expect($b->id)->not->toBe($a->id)->and($a->fresh()->vigente)->toBeFalse();
});
