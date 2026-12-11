<?php

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Servicios\ConsultaDiasInhabiles;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario] = prepararProductos($this);
});

function crearCalendarioApi($prueba): array
{
    $cal = $prueba->postJson('/api/v1/calendarios-operativos', [
        'clave' => 'GENERAL', 'nombre' => 'Calendario general', 'dias_descanso' => [7],
    ])->assertCreated()->json('data');
    $prueba->postJson("/api/v1/calendarios-operativos/{$cal['uuid']}/dias-inhabiles", ['fecha' => '2026-03-16', 'descripcion' => 'Natalicio de Benito Juárez'])->assertCreated();

    return $cal;
}

it('administra calendarios y días inhábiles por API', function () {
    $cal = crearCalendarioApi($this);

    $this->postJson("/api/v1/calendarios-operativos/{$cal['uuid']}/dias-inhabiles", ['fecha' => '2026-03-16', 'descripcion' => 'Duplicado'])->assertStatus(422);
    $dia = $this->postJson("/api/v1/calendarios-operativos/{$cal['uuid']}/dias-inhabiles", ['fecha' => '2026-12-25', 'descripcion' => 'Navidad'])->assertCreated()->json('data');

    $this->getJson("/api/v1/calendarios-operativos/{$cal['uuid']}/dias-inhabiles?desde=2026-12-01")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.fecha', '2026-12-25');

    $this->patchJson("/api/v1/calendarios-operativos/{$cal['uuid']}", ['dias_descanso' => [7, 6]])
        ->assertOk()->assertJsonPath('data.dias_descanso', [6, 7]);
    $this->patchJson("/api/v1/calendarios-operativos/{$cal['uuid']}", ['dias_descanso' => [1, 2, 3, 4, 5, 6, 7]])->assertStatus(422);

    $this->deleteJson("/api/v1/dias-inhabiles/{$dia['uuid']}")->assertNoContent();
    $this->getJson('/api/v1/calendarios-operativos')->assertOk()->assertJsonCount(1, 'data');
});

it('implementa el contrato CalendarioHabil del motor (descanso semanal + feriados)', function () {
    $cal = crearCalendarioApi($this);
    $modelo = CalendarioOperativo::query()->where('uuid', $cal['uuid'])->firstOrFail();
    $consulta = app(ConsultaDiasInhabiles::class);
    $habil = $consulta->calendarioHabil($modelo);

    expect($habil->esHabil(new DateTimeImmutable('2026-03-15')))->toBeFalse() // domingo
        ->and($habil->esHabil(new DateTimeImmutable('2026-03-16')))->toBeFalse() // feriado
        ->and($habil->esHabil(new DateTimeImmutable('2026-03-17')))->toBeTrue()
        ->and($consulta->ajustar($modelo, new DateTimeImmutable('2026-03-15'), AjusteDiaInhabil::SiguienteHabil)->format('Y-m-d'))->toBe('2026-03-17')
        ->and($consulta->ajustar($modelo, new DateTimeImmutable('2026-03-16'), AjusteDiaInhabil::AnteriorHabil)->format('Y-m-d'))->toBe('2026-03-14');
});

it('la simulación recorre vencimientos inhábiles según el calendario de la versión', function () {
    $cal = crearCalendarioApi($this);
    [$p, $v] = productoConBorrador();
    $this->patchJson("/api/v1/versiones-producto/{$v->uuid}", [
        'calendario_operativo' => $cal['uuid'], 'ajuste_dia_inhabil' => 'siguiente_habil',
    ])->assertOk()->assertJsonPath('data.configuracion.calendario.calendario_operativo_uuid', $cal['uuid']);
    publicarVersion($v, $this->usuario);

    // Desembolso domingo 2026-03-08, semanal: 1er vencimiento nominal domingo 15 -> lunes 16 (feriado) -> martes 17.
    $cuotas = $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => '2000.00', 'plazo' => 4, 'frecuencia' => 'semanal', 'fecha_desembolso' => '2026-03-08',
    ])->assertOk()->json('data.tabla.cuotas');

    expect($cuotas[0]['fecha_vencimiento'])->toBe('2026-03-17')
        ->and($cuotas[1]['fecha_vencimiento'])->toBe('2026-03-23'); // domingo 22 -> lunes 23
});

it('exige calendario cuando hay ajuste por día inhábil', function () {
    [, $v] = productoConBorrador();
    app(ActualizarVersionBorrador::class)->ejecutar($v, ['ajuste_dia_inhabil' => 'siguiente_habil']);

    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/validar")
        ->assertOk()->assertJsonPath('data.publicable', false)
        ->assertJsonStructure(['data' => ['errores' => ['calendario_operativo']]]);
});
