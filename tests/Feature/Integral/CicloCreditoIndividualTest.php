<?php

/*
| Prueba integral (a): ciclo completo de un crédito individual SOLO por la API pública /api/v1.
| Los valores esperados están calculados a mano en los comentarios (no con el código del sistema).
*/

use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-02 10:00:00');
    Storage::fake((string) (config('corelana.reportes.disco') ?? config('filesystems.default', 'local')));
    Storage::fake((string) config('documentos.disco', 'local'));
    $this->api = new ClienteApiIntegral($this);
    compartirConexionReportes();
});

afterEach(fn () => Carbon::setTestNow());

it('ciclo completo de crédito individual', function () {
    $e = escenarioEmpresa($this, $this->api);
    prepararCampoApi($this->api, $e);
    $o = originarApi($this->api, $e, 'María López Hernández', ['ruta_uuid' => $e['ruta_uuid']]);
    // Contrato: prefijo de sucursal ORI + año 26 + letra de frecuencia S (semanal) + consecutivo 0001.
    $contrato = $o['detalle']['contrato']['numero_contrato'] ?? $o['detalle']['contrato']['numero'] ?? null;
    expect($o['detalle']['estado'])->toBe('lista_para_desembolso')
        ->and($contrato)->toBe('ORI26S0001');

    prepararCajaApi($this->api, $e);
    $d = desembolsarEfectivoApi($this->api, $e, 'ORI26S0001');
    $api = $this->api;
    $emp = $e['empresa'];
    $cu = $d['desembolso']['credito_uuid'];

    // Descuentos al desembolso: APERTURA 2 % × 10,000 = 200.00; SEGVIDA = 150.00 ⇒ 350.00; neto = 9,650.00.
    expect($d['solicitud_desembolso']['total_descuentos'])->toBe('350.00')
        ->and($d['solicitud_desembolso']['neto_a_entregar'])->toBe('9650.00')
        ->and($d['desembolso']['estado'])->toBe('ejecutada')
        ->and($d['desembolso']['monto_neto_entregado'])->toBe('9650.00')
        ->and($d['desembolso']['estado_credito'])->toBe('vigente');

    // Calendario (cálculo independiente, Decimal de Python): i = 0.12 / 52 = 0.00230769…;
    // cuota = 10000·i / (1 − (1+i)^−4) = 2514.4397 → 2514.44. Interés por periodo = saldo × i (2 dec.):
    //   1: 23.08 / cap 2491.36 → 7508.64 · 2: 17.33 / 2497.11 → 5011.53 · 3: 11.57 / 2502.87 → 2508.66
    //   4: 5.79 / 2508.66 (ajuste) = 2514.45.
    $cal = exigir($api->como($e['admin'], $emp)->get("creditos/{$cu}/calendario"), 200, 'calendario');
    $cuotas = $cal['cuotas'] ?? $cal;
    expect(array_map(fn ($c) => [$c['numero'], $c['fecha_vencimiento'], $c['monto_programado'], $c['saldo_capital_final']], $cuotas))->toBe([
        [1, '2026-03-09', '2514.44', '7508.64'],
        [2, '2026-03-16', '2514.44', '5011.53'],
        [3, '2026-03-23', '2514.44', '2508.66'],
        [4, '2026-03-30', '2514.45', '0.00'],
    ]);

    // ---- Cobro 1: caja de sucursal, 2026-03-09 (vencimiento de la cuota 1), monto exacto de la cuota.
    Carbon::setTestNow('2026-03-09 11:00:00');
    $p1 = exigir($api->como($e['cajero'], $emp)->post('pagos/caja', ['credito_uuid' => $cu, 'monto' => '2514.44', 'caja_uuid' => $e['caja_uuid']]), [200, 201], 'cobro en caja');
    // Saldo total inicial = 10,000 + 23.08 + 17.33 + 11.57 + 5.79 = 10,057.77 ⇒ después: 7,543.33.
    expect($p1['estado'])->toBe('aplicado')->and($p1['canal'])->toBe('caja_sucursal')
        ->and($p1['saldo_anterior'])->toBe('10057.77')->and($p1['saldo_posterior'])->toBe('7543.33');

    // ---- Cobro 2: gestor en campo, offline, sincronizado el 2026-03-16.
    Carbon::setTestNow('2026-03-16 09:00:00');
    $api->como($e['gestor'], $emp);
    exigir($api->postSin('sincronizacion/inicio', ['version_app' => '1.0.0', 'reloj_dispositivo' => now()->toIso8601String()]), 200, 'inicio de sincronización');
    $paq = exigir($api->get('sincronizacion/paquete?secciones=cartera,cobros_hoy'), 200, 'paquete');
    Carbon::setTestNow('2026-03-16 18:00:00');
    $op = idem();
    $r2 = exigir($api->post('sincronizacion/operaciones', ['lote_uuid' => idem(), 'operaciones' => [[
        'uuid_cliente' => $op, 'tipo' => 'pago', 'capturado_en' => '2026-03-16T15:30:00Z', 'agrupador' => 'credito:'.$cu,
        'carga' => ['credito_uuid' => $cu, 'monto' => '2514.44', 'medio' => 'efectivo', 'ruta_uuid' => $e['ruta_uuid'], 'latitud' => 19.43, 'longitud' => -99.13],
    ]]]), 200, 'sincronizar cobro de campo');
    expect($r2[0]['estado'])->toBe('aplicada')->and($r2[0]['referencias']['pago_uuid'] ?? null)->toBeString();
    // El paquete del gestor trae su cartera (crédito de su ruta) y la referencia de pago del crédito.
    expect($paq['secciones'][0]['upserts'][0]['datos']['numero_contrato'])->toBe('ORI26S0001')
        ->and($paq['secciones'][0]['upserts'][0]['datos']['saldo_total'])->toBe('7543.33');
    $pago2 = exigir($api->como($e['admin'], $emp)->get('pagos/'.$r2[0]['referencias']['pago_uuid']), 200, 'pago de campo');
    expect($pago2['monto_aplicado'])->toBe('2514.44')->and($pago2['saldo_posterior'])->toBe('5028.89');
    $referencia = $paq['secciones'][0]['upserts'][0]['datos']['referencia_pago'];

    // ---- Cobro 3: depósito bancario referenciado, 2026-03-23.
    Carbon::setTestNow('2026-03-23 12:00:00');
    $mov = exigir($api->como($e['tesorero'], $emp)->post('tesoreria/movimientos', [
        'cuenta' => $e['cuenta_bancaria_uuid'], 'fecha_operacion' => '2026-03-23', 'fecha_valor' => '2026-03-23', 'abono' => '2514.44',
        'referencia' => $referencia, 'concepto' => 'DEPOSITO REFERENCIADO '.$referencia,
    ]), 201, 'movimiento bancario');
    // El tesorero registra el pago bancario (rol base con pagos.pago.registrar_bancario).
    $p3 = exigir($api->como($e['tesorero'], $emp)->post('pagos/bancarios', ['movimiento_bancario_uuid' => $mov['uuid']]), [200, 201], 'pago bancario');
    expect($p3['canal'])->toBe('banco')->and($p3['referencia'])->toBe($referencia)->and($p3['saldo_posterior'])->toBe('2514.45');
    $saldo = exigir($api->como($e['admin'], $emp)->get("creditos/{$cu}"), 200, 'crédito')['saldo'];
    // Saldos por concepto tras 3 cuotas: capital 2,508.66; interés 5.79 (cuota 4); pagado 3 × 2,514.44 = 7,543.32.
    expect([$saldo['saldo_capital'], $saldo['saldo_interes'], $saldo['saldo_moratorio'], $saldo['saldo_total'], $saldo['total_pagado'], $saldo['cuotas_pagadas']])
        ->toBe(['2508.66', '5.79', '0.00', '2514.45', '7543.32', 3]);

    // ---- Pólizas: toda póliza generada por el flujo cuadra (Σ cargos = Σ abonos) — leídas por el contador.
    relevarOutbox();
    $api->como($e['contador'], $emp);
    $polizas = exigir($api->get('contabilidad/polizas?por_pagina=200'), 200, 'pólizas');
    $resumen = [];
    foreach ($polizas as $pz) {
        $det = exigir($api->get('contabilidad/polizas/'.$pz['uuid']), 200, 'póliza');
        // Sumas exactas con BigDecimal (sin floats).
        $cargos = array_reduce($det['partidas'], fn (BigDecimal $t, $l) => $t->plus((string) ($l['cargo'] ?? '0')), BigDecimal::of('0'))->toScale(2);
        $abonos = array_reduce($det['partidas'], fn (BigDecimal $t, $l) => $t->plus((string) ($l['abono'] ?? '0')), BigDecimal::of('0'))->toScale(2);
        $resumen[] = [($det['origen']['evento_tipo'] ?? $det['tipo']), (string) $cargos, (string) $abonos];
    }
    // 6 pólizas: fondeo enviado/recibido (20,000; el movimiento fondeo_entrada de la caja no duplica póliza),
    // desembolso y 3 pagos.
    expect($resumen)->toHaveCount(6);
    foreach ($resumen as [$evento, $cargos, $abonos]) {
        expect($cargos)->toBe($abonos, "Póliza {$evento} descuadrada");
    }
    expect(collect($resumen)->where(0, 'pago.aplicado')->pluck(1)->all())->toBe(['2514.44', '2514.44', '2514.44']);

    // ---- Corte de cartera al 2026-03-23, cerrado el 24 de madrugada.
    Carbon::setTestNow('2026-03-24 01:00:00');
    $corte1 = exigir($api->como($e['admin'], $emp)->post('reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-03-23']), [200, 201], 'cerrar corte');
    $detalle1 = exigir($api->get('reportes/cortes/'.$corte1['uuid']), 200, 'corte');
    // Snapshot al corte: capital 10,000 − 2,491.36 − 2,497.11 − 2,502.87 = 2,508.66; saldo actual = 2,508.66 + 5.79 = 2,514.45.
    $sumas1 = $detalle1['snapshots'][0]['sumas_control'];
    expect($detalle1['estado'])->toBe('cerrado')
        ->and($detalle1['snapshots'][0]['filas'])->toBe(1)
        ->and($sumas1)->toBe(['saldo_actual' => '2514.45', 'saldo_capital' => '2508.66', 'cartera_vencida' => '0.00']);
    $agregados1 = exigir($api->get('reportes/cortes/'.$corte1['uuid'].'/agregados?por=sucursal'), 200, 'agregados');
    // Regla 3: el grupo es el uuid público de la sucursal (nunca el id interno) y trae su nombre.
    expect($agregados1['por'])->toBe('sucursal')
        ->and($agregados1['grupos'][0]['grupo'])->toBe($e['sucursal_uuid'])
        ->and($agregados1['grupos'][0]['nombre'])->toBe('Sucursal ORI')
        ->and($agregados1['grupos'][0]['contratos'])->toBe(1);

    // ---- Pago extemporáneo: registrado el 24 (después del cierre) con fecha valor 23.
    //      Prelación por cuota: interés de la cuota 4 = 5.79; capital = 100.00 − 5.79 = 94.21.
    Carbon::setTestNow('2026-03-24 10:00:00');
    $p4 = exigir($api->como($e['cajero'], $emp)->post('pagos/caja', ['credito_uuid' => $cu, 'monto' => '100.00', 'fecha_valor' => '2026-03-23', 'caja_uuid' => $e['caja_uuid']]), [200, 201], 'pago extemporáneo');
    expect($p4['estado'])->toBe('aplicado')
        ->and($p4['fecha_valor'])->toBe('2026-03-23')
        ->and($p4['saldo_anterior'])->toBe('2514.45')
        ->and($p4['saldo_posterior'])->toBe('2414.45');

    // El corte cerrado no cambia (mismo snapshot y mismos agregados).
    $api->como($e['admin'], $emp);
    expect(exigir($api->get('reportes/cortes/'.$corte1['uuid']), 200, 'corte')['snapshots'][0]['sumas_control'])->toBe($sumas1)
        ->and(exigir($api->get('reportes/cortes/'.$corte1['uuid'].'/agregados?por=sucursal'), 200, 'agregados'))->toBe($agregados1);

    // El siguiente corte (al 24) toma el pago: capital 2,508.66 − 94.21 = 2,414.45; saldo actual 2,414.45 (interés 0).
    Carbon::setTestNow('2026-03-25 01:00:00');
    $corte2 = exigir($api->post('reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-03-24']), [200, 201], 'cerrar corte 2');
    $detalle2 = exigir($api->get('reportes/cortes/'.$corte2['uuid']), 200, 'corte 2');
    expect($detalle2['secuencia'])->toBe(2)
        ->and($detalle2['snapshots'][0]['sumas_control'])->toBe(['saldo_actual' => '2414.45', 'saldo_capital' => '2414.45', 'cartera_vencida' => '0.00'])
        ->and($detalle2['resumen']['movimientos']['creditos.movimientos_credito'] ?? 0)->toBeGreaterThanOrEqual(1);

    // ---- Reporte asíncrono «Analítico de saldos» (compatible Lendus) del corte 1: se encola y lo procesa el despachador.
    $sol = exigir($api->post('reportes/solicitudes', ['tipo' => 'saldos_lendus', 'formato' => 'csv', 'parametros' => ['corte' => $corte1['uuid']]]), [200, 201, 202], 'solicitar reporte');
    Artisan::call('corelana:reportes:despachar');
    $estado = exigir($api->get('reportes/solicitudes/'.$sol['uuid']), 200, 'estado del reporte');
    expect($estado['estado'])->toBe('completado', json_encode($estado));
    $enlace = exigir($api->post('reportes/solicitudes/'.$sol['uuid'].'/enlace'), [200, 201], 'enlace de descarga');
    olvidarAutenticacion();
    $csv = $this->get($enlace['url'])->assertOk()->streamedContent();
    $lineas = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), preg_split('/\r?\n/', ltrim($csv, "\u{FEFF}")) ?: []);
    $encabezado = collect($lineas)->first(fn ($l) => in_array('Contrato', $l, true));
    $fila = collect($lineas)->first(fn ($l) => in_array('ORI26S0001', $l, true));
    expect($encabezado)->not->toBeNull()->and($fila)->not->toBeNull();
    $col = array_combine($encabezado, array_slice(array_pad($fila, count($encabezado), null), 0, count($encabezado)));
    // Fila del corte 1 (antes del pago extemporáneo): 3 pagos de 2,514.44 = 7,543.32.
    expect($col['Contrato'])->toBe('ORI26S0001')
        ->and($col['Saldo capital'])->toBe('2508.66')
        ->and($col['Saldo actual'])->toBe('2514.45')
        ->and($col['Total pagado'])->toBe('7543.32')
        ->and($col['Capital'])->toBe('10000.00')
        ->and((int) $col['Pagos realizados'])->toBe(3);

    // Ningún consumidor de eventos falló durante todo el flujo.
    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
