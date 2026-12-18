<?php

/*
| Prueba integral (d): renovación por la API pública. Crédito con saldo → nueva solicitud (origen renovación) →
| el desembolso del nuevo liquida EXACTO el anterior (descuento liquidacion_credito) → relación entre créditos.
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

it('la renovación liquida el crédito anterior exacto y los liga', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    $o1 = originarApi($api, $e, 'Lucía Torres Gómez');
    prepararCajaApi($api, $e, '30000.00');
    $d1 = desembolsarEfectivoApi($api, $e, 'ORI26S0001');
    $anterior = $d1['desembolso']['credito_uuid'];

    // 03-09: paga la cuota 1 (2,514.44) ⇒ capital insoluto 10,000 − 2,491.36 = 7,508.64, sin días devengados después.
    Carbon::setTestNow('2026-03-09 10:00:00');
    exigir($api->como($e['cajero'], $emp)->post('pagos/caja', ['credito_uuid' => $anterior, 'monto' => '2514.44', 'caja_uuid' => $e['caja_uuid']]), [200, 201], 'cuota 1');
    $cot = exigir($api->como($e['admin'], $emp)->get("creditos/{$anterior}/cotizacion-liquidacion?fecha=2026-03-09"), 200, 'cotización de liquidación');
    expect($cot['total'] ?? $cot['monto_liquidacion'] ?? null)->toBe('7508.64', json_encode($cot));

    // Renovación: misma persona, origen renovación ⇒ contrato ORI26S0002.
    $o2 = originarApi($api, $e, 'Lucía Torres Gómez', ['origen_credito' => 'renovacion', 'fecha_desembolso_estimada' => '2026-03-09', 'fecha_primer_pago_estimada' => '2026-03-16'], $o1['cliente'], $o1['persona']);
    expect($o2['detalle']['contrato']['numero_contrato'] ?? null)->toBe('ORI26S0002');

    relevarOutbox();
    $lista = exigir($api->como($e['tesorero'], $emp)->get('desembolsos/solicitudes?estado=pendiente'), 200, 'solicitudes');
    $sd = collect($lista)->first(fn ($s) => ($s['credito']['numero_contrato'] ?? null) === 'ORI26S0002');
    expect($sd)->not->toBeNull();
    // La versión tiene renovacion_liquidar_con_nuevo=true: la solicitud de desembolso de la renovación incorpora
    // sola la liquidación del crédito anterior de la misma persona y producto, cotizada a la fecha programada.
    $det = exigir($api->get('desembolsos/solicitudes/'.$sd['uuid']), 200, 'detalle solicitud de desembolso');
    // Descuentos: apertura 200.00 + seguro 150.00 + liquidación 7,508.64 = 7,858.64; neto = 10,000 − 7,858.64 = 2,141.36.
    $liq = collect($det['descuentos'])->firstWhere('tipo', 'liquidacion_credito');
    expect($liq['monto'])->toBe('7508.64')
        ->and($liq['credito_liquidado_uuid'])->toBe($anterior)
        ->and($det['total_descuentos'])->toBe('7858.64')
        ->and($det['neto_a_entregar'])->toBe('2141.36');

    exigir($api->post('desembolsos/solicitudes/'.$sd['uuid'].'/autorizar', ['comentario' => 'Renovación']), [200, 201], 'autorizar');
    $ej = exigir($api->como($e['cajero'], $emp)->post('desembolsos/solicitudes/'.$sd['uuid'].'/ejecutar-efectivo', ['caja' => $e['caja_uuid']]), [200, 201], 'ejecutar renovación');
    expect($ej['estado'])->toBe('ejecutada')->and($ej['monto_neto_entregado'])->toBe('2141.36');

    // El anterior quedó liquidado con saldo 0; el nuevo vigente.
    $api->como($e['admin'], $emp);
    $viejo = exigir($api->get("creditos/{$anterior}"), 200, 'crédito anterior');
    expect($viejo['estado'])->toBe('liquidado')
        ->and($viejo['saldo']['saldo_total'])->toBe('0.00')
        ->and($viejo['saldo']['saldo_capital'])->toBe('0.00');
    $nuevo = exigir($api->get('creditos/'.$ej['credito_uuid']), 200, 'crédito nuevo');
    expect($nuevo['estado'])->toBe('vigente')->and($nuevo['origen_credito'])->toBe('renovacion');

    // Vínculo visible por API: el desembolso del nuevo registra el crédito liquidado.
    $des = exigir($api->get('desembolsos/'.$ej['desembolso_uuid']), 200, 'desembolso');
    expect(json_encode($des))->toContain($anterior);

    // Relación entre créditos (renovación) visible en el árbol de Reestructuras desde cualquiera de los dos.
    relevarOutbox();
    foreach ([$ej['credito_uuid'], $anterior] as $desde) {
        $arbol = exigir($api->get("reestructuras/creditos/{$desde}/arbol"), 200, 'árbol de créditos');
        expect(collect($arbol['nodos'] ?? [])->pluck('credito_uuid')->sort()->values()->all())->toBe(collect([$anterior, $ej['credito_uuid']])->sort()->values()->all(), json_encode($arbol));
        $arista = collect($arbol['relaciones'] ?? $arbol['aristas'] ?? [])->first();
        expect($arista)->not->toBeNull(json_encode($arbol))
            ->and($arista['tipo'])->toBe('renovacion')
            ->and($arista['monto_liquidado'] ?? null)->toBe('7508.64');
    }

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
