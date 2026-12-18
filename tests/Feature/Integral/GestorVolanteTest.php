<?php

/*
| Prueba integral (c): gestor volante cubriendo una ruta por la API pública.
| Lo cobrado entra a SU caja; la atribución KPI es al volante (gestor operativo) y a la ruta;
| el titular conserva la meta. Efectividad por persona y por ruta.
*/

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-02 10:00:00');
    Storage::fake((string) config('documentos.disco', 'local'));
    $this->api = new ClienteApiIntegral($this);
    compartirConexionReportes();
});

afterEach(fn () => Carbon::setTestNow());

it('el volante cobra en su caja y la efectividad se atribuye a él y a la ruta', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCampoApi($api, $e);
    originarApi($api, $e, 'Rosa Díaz Luna', ['ruta_uuid' => $e['ruta_uuid']]);
    prepararCajaApi($api, $e);
    $d = desembolsarEfectivoApi($api, $e, 'ORI26S0001');
    $cu = $d['desembolso']['credito_uuid'];

    // Periodo de cobranza 09–15 de marzo: la meta se fotografía al abrir.
    // Cuota 1 (vence 03-09): capital 2,491.36 + interés 23.08 = 2,514.44, asignada al TITULAR y a la ruta R1.
    $periodo = exigir($api->como($e['admin'], $emp)->post('cobranza/periodos', ['clave' => 'S11', 'nombre' => 'Semana 11', 'desde' => '2026-03-09', 'hasta' => '2026-03-15']), 201, 'periodo de cobranza');

    // El gerente registra la cobertura de R1 por el volante (titular de vacaciones) y otro responsable la autoriza.
    Carbon::setTestNow('2026-03-08 18:00:00');
    $cob = exigir($api->como($e['supervisor'], $emp)->post('rutas/coberturas', [
        'ruta_uuid' => $e['ruta_uuid'], 'gestor_volante_uuid' => $e['volante']->uuid, 'motivo' => 'vacaciones',
        'desde' => '2026-03-09T00:00:00Z', 'hasta' => '2026-03-14T23:59:00Z', 'detalle' => 'Vacaciones del titular',
    ]), 201, 'cobertura');
    exigir($api->como($e['gerente'], $emp)->post('rutas/coberturas/'.$cob['uuid'].'/autorizar'), [200, 201], 'autorizar cobertura');

    // 03-09: el volante cobra la cuota 1 en campo (offline → sincronización).
    Carbon::setTestNow('2026-03-09 18:00:00');
    $api->como($e['volante'], $emp);
    exigir($api->postSin('sincronizacion/inicio', ['version_app' => '1.0.0', 'reloj_dispositivo' => now()->toIso8601String()]), 200, 'inicio');
    $r = exigir($api->post('sincronizacion/operaciones', ['operaciones' => [[
        'uuid_cliente' => idem(), 'tipo' => 'pago', 'capturado_en' => '2026-03-09T16:00:00Z',
        'carga' => ['credito_uuid' => $cu, 'monto' => '2514.44', 'ruta_uuid' => $e['ruta_uuid'], 'cobertura_uuid' => $cob['uuid']],
    ]]]), 200, 'cobro del volante');
    expect($r[0]['estado'])->toBe('aplicada', json_encode($r));

    // El efectivo entró a la caja del VOLANTE (no a la del titular), con ruta y cobertura.
    $movsVolante = exigir($api->get('caja/sesiones/'.$e['sesion_volante_uuid'].'/movimientos'), 200, 'movimientos caja volante');
    $ingreso = collect($movsVolante)->firstWhere('tipo', 'ingreso_pago');
    expect($ingreso)->not->toBeNull()->and($ingreso['monto'])->toBe('2514.44');
    $movsTitular = exigir($api->como($e['gestor'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid'].'/movimientos'), 200, 'movimientos caja titular');
    expect(collect($movsTitular)->where('tipo', 'ingreso_pago'))->toBeEmpty();

    // Efectividad (periodo abierto ⇒ en vivo).
    $api->como($e['admin'], $emp);
    $porGestor = exigir($api->get('cobranza/periodos/'.$periodo['uuid'].'/efectividad?alcance=gestor'), 200, 'efectividad por gestor');
    $porRuta = exigir($api->get('cobranza/periodos/'.$periodo['uuid'].'/efectividad?alcance=ruta'), 200, 'efectividad por ruta');
    $fila = fn (array $filas, string $uuid) => collect($filas)->firstWhere('alcance_uuid', $uuid);

    // Titular: meta 2,514.44, cobrado 0 (no cobró él) ⇒ efectividad 0, mora 2,514.44.
    $titular = $fila($porGestor, $e['gestor']->uuid);
    expect($titular)->not->toBeNull(json_encode($porGestor))
        ->and([$titular['monto_meta'], $titular['cobrado_total'], $titular['porcentaje_efectividad'], $titular['mora']])->toBe(['2514.44', '0.00', '0.000000000000', '2514.44']);
    // Volante: sin meta propia, cobrado 2,514.44 en tramo sano (fecha valor = vencimiento) ⇒ porcentajes nulos (meta 0).
    $volante = $fila($porGestor, $e['volante']->uuid);
    expect([$volante['monto_meta'], $volante['cobrado_sano'], $volante['cobrado_total'], $volante['porcentaje_efectividad'], $volante['contratos_cobrados']])
        ->toBe(['0.00', '2514.44', '2514.44', null, 1]);
    // Ruta R1: meta 2,514.44 y cobrado 2,514.44 ⇒ 1.000000000000.
    $ruta = $fila($porRuta, $e['ruta_uuid']);
    expect([$ruta['monto_meta'], $ruta['cobrado_total'], $ruta['porcentaje_efectividad'], $ruta['mora']])->toBe(['2514.44', '2514.44', '1.000000000000', '0.00']);

    // El pago registra al volante como operador (gestor operativo); el crédito sigue con su titular.
    $pago = exigir($api->get('pagos/'.$r[0]['referencias']['pago_uuid']), 200, 'pago');
    expect(json_encode($pago))->toContain($e['volante']->uuid);
    expect(exigir($api->get('creditos/'.$cu), 200, 'crédito')['gestor_uuid'])->toBe($e['gestor']->uuid);

    // Mi efectividad (vista del volante).
    $mia = exigir($api->como($e['volante'], $emp)->get('cobranza/periodos/'.$periodo['uuid'].'/mi-efectividad'), 200, 'mi efectividad');
    expect(json_encode($mia))->toContain('2514.44');

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
