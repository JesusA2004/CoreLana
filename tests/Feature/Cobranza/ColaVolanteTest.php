<?php

use App\Dominios\Cobranza\Datos\DatosGestion;
use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Enums\CanalGestion;
use App\Dominios\Cobranza\Servicios\ColaCobranza;
use App\Dominios\Cobranza\Servicios\ConfiguracionCobranza;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Dominios\Cobranza\Servicios\ServicioTareasVolante;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Cola de cobranza con pesos por omisión: días 1, monto 1 por cada 100, promesa hoy 50, cuota hoy 30,
 * sin gestión (3 días) 20, siguiente acción 25. Fecha de negocio: 2026-03-15 (vence la cuota 2).
 */

beforeEach(function () {
    $this->c = cobEscenario($this);
});

it('ordena los cobros de hoy por puntaje calculado a mano', function () {
    $c = $this->c;
    $x1 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);          // cuota 1 sin pagar + cuota 2 hoy
    $x2 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);          // cuota 1 pagada, cuota 2 hoy, gestión hoy
    $x3 = cobCredito($c, $c['gestor_a'], $c['ruta_1'], '2026-02-20'); // primera cuota 2026-03-20; promesa hoy
    $xb = cobCredito($c, $c['gestor_b'], $c['ruta_2']);          // de otro gestor

    cobHoy('2026-02-15');
    cobPagar($x2, '888.49', '2026-02-15', $c['gestor_a']);
    cobHoy('2026-03-15');
    app(ServicioPromesas::class)->registrar($c['gestor_a'], $x3, new DatosPromesa('500.00', '2026-03-15'), 'llamada');
    app(ServicioGestiones::class)->registrar($c['gestor_a'], new DatosGestion($x2->id, CanalGestion::Visita, 'contactado', CarbonImmutable::now()));

    $cola = app(ColaCobranza::class)->para($c['gestor_a']);

    // x1: 28 días (02-15→03-15) + 1776.98/100 + 30 (cuota hoy) + 20 (sin gestión) = 95.7698 → 95.77
    // x3: 50 (promesa hoy) + 20 (sin gestión) = 70.00
    // x2: 888.49/100 + 30 (cuota hoy) = 38.8849 → 38.88 (gestión hoy)
    expect(array_map(fn ($e) => [$e->numeroContrato, $e->puntaje, $e->diasAtraso, $e->montoExigible], $cola))->toBe([
        [$x1->numero_contrato, '95.77', 28, '1776.98'],
        [$x3->numero_contrato, '70.00', 0, '0.00'],
        [$x2->numero_contrato, '38.88', 0, '888.49'],
    ]);
    expect($cola[0]->montoVencido)->toBe('888.49')->and($cola[0]->montoHoy)->toBe('888.49')
        ->and($cola[0]->motivos)->toBe(['dias_atraso', 'monto_exigible', 'cuota_vence_hoy', 'sin_gestion_reciente'])
        ->and($cola[1]->promesa['monto'])->toBe('500.00');
    expect(collect($cola)->pluck('numeroContrato')->all())->not->toContain($xb->numero_contrato);

    // API propia (mismo cálculo) y sección offline cobranza_hoy.
    Sanctum::actingAs($c['gestor_a']);
    $this->getJson('/api/v1/cobranza/cola')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.credito_uuid', $x1->uuid)
        ->assertJsonPath('data.0.puntaje', '95.77')
        ->assertJsonPath('data.0.origen', 'titular');

    // Pesos configurables (cadena decimal): sin peso por días ni monto, x3 (promesa) pasa al primer lugar.
    app(ConfiguracionCobranza::class)->guardar(['cobranza.cola.peso_dias_atraso' => '0', 'cobranza.cola.peso_monto_exigible' => '0'], $c['usuario']->id);
    $cola = app(ColaCobranza::class)->para($c['gestor_a']);
    // x3: 50 + 20 = 70.00; x1: 30 + 20 = 50.00; x2: 30.00
    expect(array_map(fn ($e) => [$e->numeroContrato, $e->puntaje], $cola))->toBe([
        [$x3->numero_contrato, '70.00'], [$x1->numero_contrato, '50.00'], [$x2->numero_contrato, '30.00'],
    ]);
});

it('el volante solo ve las cuentas que le asigna el gerente durante la cobertura', function () {
    $c = $this->c;
    $x1 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $x2 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-03-15');

    $coberturas = app(ServicioCoberturas::class);
    $cob = $coberturas->crear($c['ruta_1'], $c['volante'], [
        'motivo' => 'vacaciones', 'desde' => CarbonImmutable::parse('2026-03-15 14:00', 'UTC'), 'hasta' => CarbonImmutable::parse('2026-03-20 14:00', 'UTC'),
    ], $c['usuario']);
    $cob = $coberturas->autorizar($cob, $c['gerente']);

    $cola = app(ColaCobranza::class);
    // Titular ausente: sus créditos los opera el volante, pero el volante aún no tiene cuentas asignadas.
    expect($cola->para($c['gestor_a']))->toBe([])
        ->and($cola->para($c['volante']))->toBe([]);

    // Nadie se asigna cuentas a sí mismo.
    expect(fn () => app(ServicioTareasVolante::class)->asignar($c['volante'], $c['volante'], [$x1->id], CarbonImmutable::now(), CarbonImmutable::parse('2026-03-20 14:00', 'UTC'), $cob, 'auto'))
        ->toThrow(AuthorizationException::class);

    Sanctum::actingAs($c['gerente']);
    $r = $this->postJson('/api/v1/cobranza/tareas-volante', [
        'volante_uuid' => $c['volante']->uuid, 'creditos' => [$x1->uuid], 'hasta' => '2026-03-20T14:00:00Z',
        'cobertura_uuid' => $cob->uuid, 'motivo' => 'Cobrar cuota vencida',
    ])->assertCreated();
    $tareaUuid = $r->json('data.0.uuid');

    $visto = $cola->para($c['volante']);
    expect(array_map(fn ($e) => [$e->numeroContrato, $e->origen->value], $visto))->toBe([[$x1->numero_contrato, 'tarea']])
        ->and(DB::table('asignaciones_cartera')->where('credito_id', $x1->id)->where('rol', 'volante_temporal')->whereNull('vigente_hasta')->value('usuario_id'))->toBe($c['volante']->id);

    // Con la opción de ver la ruta cubierta completa, el volante ve x1 (tarea) y x2 (cobertura).
    app(ConfiguracionCobranza::class)->guardar(['cobranza.cola.volante_ve_ruta_completa' => true], $c['usuario']->id);
    expect(collect(app(ColaCobranza::class)->para($c['volante']))->map(fn ($e) => $e->numeroContrato.':'.$e->origen->value)->sort()->values()->all())
        ->toBe(collect([$x1->numero_contrato.':cobertura', $x2->numero_contrato.':cobertura'])->sort()->values()->all());
    app(ConfiguracionCobranza::class)->guardar(['cobranza.cola.volante_ve_ruta_completa' => false], $c['usuario']->id);

    // Al terminar la vigencia la tarea vence y se cierra el reflejo en asignaciones_cartera.
    cobHoy('2026-03-21');
    expect(app(ServicioTareasVolante::class)->vencer())->toBe(1)
        ->and(DB::table('asignaciones_tarea_cobranza')->where('uuid', $tareaUuid)->value('estado'))->toBe('vencida')
        ->and(DB::table('asignaciones_cartera')->where('credito_id', $x1->id)->where('rol', 'volante_temporal')->whereNull('vigente_hasta')->count())->toBe(0)
        ->and(app(ColaCobranza::class)->para($c['volante']))->toBe([]);
    // El titular vuelve a ver su cartera.
    expect(count(app(ColaCobranza::class)->para($c['gestor_a'])))->toBe(2);
});
