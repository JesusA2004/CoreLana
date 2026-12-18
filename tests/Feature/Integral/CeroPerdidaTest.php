<?php

/*
| Prueba integral (g): operación continua y cero pérdida (ADR 0006) por la API pública.
| 1) Lote offline cuyo acuse se pierde y se reenvía 3 veces ⇒ exactamente UN pago.
| 2) Cobro con la caja del gestor cerrada y el crédito ya liquidado ⇒ se registra con observación/revisión, nunca se rechaza.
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

it('un lote reenviado 3 veces produce un solo pago y un cobro sobre caja cerrada y crédito liquidado se registra con observación', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCampoApi($api, $e);
    originarApi($api, $e, 'Marta Ríos Vega', ['ruta_uuid' => $e['ruta_uuid']]);
    prepararCajaApi($api, $e);
    $cu = desembolsarEfectivoApi($api, $e, 'ORI26S0001')['desembolso']['credito_uuid'];

    // 1) El gestor captura offline el cobro de 2,514.40 de la cuota 1 (2,514.44; quedan 0.04 de interés) y envía el lote; el acuse "se pierde".
    Carbon::setTestNow('2026-03-09 18:00:00');
    $api->como($e['gestor'], $emp);
    exigir($api->postSin('sincronizacion/inicio', ['version_app' => '1.0.0', 'reloj_dispositivo' => now()->toIso8601String()]), 200, 'inicio');
    $lote = ['operaciones' => [[
        'uuid_cliente' => idem(), 'tipo' => 'pago', 'capturado_en' => '2026-03-09T16:00:00Z',
        'carga' => ['credito_uuid' => $cu, 'monto' => '2514.40', 'ruta_uuid' => $e['ruta_uuid']],
    ]]];
    $llave = idem();
    $primero = exigir($api->post('sincronizacion/operaciones', $lote, $llave), 200, 'envío 1');
    expect($primero[0]['estado'])->toBe('aplicada', json_encode($primero));
    // Reenvío 1: misma Idempotency-Key (la app reintenta la misma petición).
    $r2 = exigir($api->post('sincronizacion/operaciones', $lote, $llave), 200, 'reenvío misma llave');
    // Reenvíos 2 y 3: llave nueva (la app reconstruyó el lote), mismo uuid_cliente.
    $r3 = exigir($api->post('sincronizacion/operaciones', $lote), 200, 'reenvío llave nueva');
    $r4 = exigir($api->post('sincronizacion/operaciones', $lote), 200, 'reenvío llave nueva 2');
    foreach ([$r2, $r3, $r4] as $r) {
        expect($r[0]['estado'])->toBe('aplicada');
    }
    $pagos = exigir($api->como($e['admin'], $emp)->get("pagos?credito_uuid={$cu}"), 200, 'pagos del crédito');
    expect($pagos)->toHaveCount(1)->and($pagos[0]['monto'])->toBe('2514.40');
    // Saldo: 10,057.77 − 2,514.40 = 7,543.37 (una sola aplicación).
    expect(exigir($api->get("creditos/{$cu}"), 200, 'crédito')['saldo']['saldo_total'])->toBe('7543.37');

    // 2) Se liquida el crédito en sucursal con la cotización del día (capital 7,508.64 + 0.04 de interés pendiente de la cuota 1 = 7,508.68; sin devengo posterior).
    $cot = exigir($api->get("creditos/{$cu}/cotizacion-liquidacion?fecha=2026-03-09"), 200, 'cotización');
    $total = $cot['total'] ?? $cot['monto_liquidacion'];
    expect($total)->toBe('7508.68');
    exigir($api->como($e['cajero'], $emp)->post('pagos/caja', ['credito_uuid' => $cu, 'monto' => $total, 'caja_uuid' => $e['caja_uuid'], 'liquidacion' => true]), [200, 201], 'liquidación');
    expect(exigir($api->como($e['admin'], $emp)->get("creditos/{$cu}"), 200, 'crédito')['estado'])->toBe('liquidado');

    // El gestor cierra su caja entregando sus 2,514.40 a la coordinadora.
    $api->como($e['gestor'], $emp);
    exigir($api->post('caja/sesiones/'.$e['sesion_gestor_uuid'].'/cerrar', ['conteo' => conteo('2514.40'), 'coordinadora_uuid' => $e['coordinadora']->uuid, 'observaciones' => 'Cierre de ruta']), [200, 201], 'cierre caja gestor');

    // Ya en ruta y sin señal, el gestor captura OTRO cobro de 500.00 para el crédito liquidado con su caja cerrada.
    $tardio = exigir($api->post('sincronizacion/operaciones', ['operaciones' => [[
        'uuid_cliente' => idem(), 'tipo' => 'pago', 'capturado_en' => '2026-03-09T17:30:00Z',
        'carga' => ['credito_uuid' => $cu, 'monto' => '500.00', 'ruta_uuid' => $e['ruta_uuid']],
    ]]]), 200, 'cobro tardío');
    // Se aplica (crea pago y recibo) con DOS observaciones: la caja cerrada lo manda a la sesión de continuidad y el
    // crédito liquidado lo convierte en saldo a favor. Nunca se rechaza.
    expect($tardio[0]['estado'])->toBe('aplicada_con_observacion', json_encode($tardio))
        ->and(array_column($tardio[0]['observaciones'], 'codigo'))->toBe(['cobro_en_continuidad', 'credito_liquidado'])
        ->and($tardio[0]['referencias']['pago_uuid'])->toBeString()
        ->and($tardio[0]['referencias']['recibo_uuid'])->toBeString();
    $pagoTardio = exigir($api->como($e['admin'], $emp)->get('pagos/'.$tardio[0]['referencias']['pago_uuid']), 200, 'pago tardío');
    expect($pagoTardio['monto'])->toBe('500.00');
    // Dos pagos del gestor + la liquidación en caja = 3 pagos en total para el crédito.
    expect(exigir($api->get("pagos?credito_uuid={$cu}"), 200, 'pagos del crédito'))->toHaveCount(3);

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
