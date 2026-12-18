<?php

/*
| Prueba integral (b): ciclo de caja por la API pública.
| apertura → desembolso + cobro → gasto pagado de caja → cierre con entrega TOTAL a la coordinadora →
| recepción con diferencia (faltante a cargo del cajero) → bóveda → depósito a banco → conciliación.
| Ciclo estricto: doble apertura y doble cierre rechazados.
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

it('apertura, cobros, gasto, cierre con entrega a coordinadora, diferencia, bóveda, depósito y conciliación', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    $o = originarApi($api, $e, 'Juana Pérez Ruiz');
    prepararCajaApi($api, $e); // sesión del cajero abierta con el fondeo de 20,000.00 recibido de Tesorería

    // Ciclo estricto: una segunda apertura con la sesión viva se rechaza.
    $doble = $api->como($e['cajero'], $emp)->post('caja/cajas/'.$e['caja_uuid'].'/sesiones', ['conteo' => []]);
    expect($doble->status())->toBe(409)->and((string) $doble->getContent())->toContain('sesion_ya_abierta');

    // Desembolso (−9,650.00) y cobro de la cuota 1 (+2,514.44) en la misma caja.
    $d = desembolsarEfectivoApi($api, $e, 'ORI26S0001');
    Carbon::setTestNow('2026-03-09 11:00:00');
    exigir($api->como($e['cajero'], $emp)->post('pagos/caja', ['credito_uuid' => $d['desembolso']['credito_uuid'], 'monto' => '2514.44', 'caja_uuid' => $e['caja_uuid']]), [200, 201], 'cobro');

    // Gasto de 500.44 (sin IVA; deja la caja en pesos enteros para contar billetes) pagado en efectivo de la caja: lo captura el ejecutivo (rol solicitante), lo autoriza el gerente, lo paga el cajero.
    $api->como($e['admin'], $emp);
    exigir($api->postSin('gastos/catalogo/instalar-base'), [200, 201], 'catálogo de gastos');
    $categoria = exigir($api->get('gastos/categorias'), 200, 'categorías')[0];
    $g = exigir($api->como($e['ejecutivo'], $emp)->post('gastos', [
        'sucursal' => $e['sucursal_uuid'], 'categoria' => $categoria['uuid'], 'concepto' => 'Papelería', 'subtotal' => '500.44', 'iva' => '0.00',
        'fecha_gasto' => '2026-03-09', 'medio_pago' => 'efectivo_caja',
    ]), 201, 'alta de gasto');
    exigir($api->post('gastos/'.$g['uuid'].'/solicitar'), [200, 201], 'solicitar gasto');
    exigir($api->como($e['gerente'], $emp)->post('gastos/'.$g['uuid'].'/autorizar', ['comentario' => 'Ok']), [200, 201], 'autorizar gasto');
    $pagado = exigir($api->como($e['cajero'], $emp)->post('gastos/'.$g['uuid'].'/pagar'), [200, 201], 'pagar gasto');
    expect($pagado['estado'])->toBeIn(['pagado', 'pendiente_comprobante', 'comprobado']);

    // Efectivo esperado en la caja: 20,000.00 − 9,650.00 + 2,514.44 − 500.44 = 12,364.00.
    $sesion = exigir($api->get('caja/sesiones/'.$e['sesion_caja_uuid']), 200, 'sesión');
    expect($sesion['saldos']['efectivo_esperado'] ?? null)->toBe('12364.00');

    // Cierre: el cajero cuenta 12,364.00 y ENTREGA todo a la coordinadora (la caja no conserva fondo).
    $cierre = exigir($api->post('caja/sesiones/'.$e['sesion_caja_uuid'].'/cerrar', [
        'conteo' => conteo('12364.00'), 'coordinadora_uuid' => $e['coordinadora']->uuid, 'observaciones' => 'Cierre del día',
    ]), [200, 201], 'cierre');
    expect($cierre['estado'])->toBe('pendiente_entrega')
        ->and($cierre['entrega']['monto'] ?? null)->toBe('12364.00');
    $entregaUuid = $cierre['entrega']['uuid'];

    // Ciclo estricto: un segundo cierre (otra Idempotency-Key) se rechaza.
    $doble = $api->post('caja/sesiones/'.$e['sesion_caja_uuid'].'/cerrar', ['conteo' => conteo('12364.00'), 'coordinadora_uuid' => $e['coordinadora']->uuid]);
    expect($doble->status())->toBe(409);

    // La coordinadora recibe con SU conteo: 12,300.00 ⇒ faltante de 64.00 a cargo del cajero.
    $rec = exigir($api->como($e['coordinadora'], $emp)->post('caja/entregas/'.$entregaUuid.'/recibir', [
        'conteo' => conteo('12300.00'), 'caja_resguardo_uuid' => $e['boveda_uuid'],
    ]), [200, 201], 'recepción de la entrega');
    expect($rec['estado'])->toBe('recibida');
    $sesionCerrada = exigir($api->como($e['cajero'], $emp)->get('caja/sesiones/'.$e['sesion_caja_uuid']), 200, 'sesión cerrada');
    expect($sesionCerrada['estado'])->toBe('cerrada');
    $difs = exigir($api->como($e['gerente'], $emp)->get('caja/diferencias?caja_uuid='.$e['caja_uuid']), 200, 'diferencias');
    $faltante = collect($difs)->first();
    expect($faltante)->not->toBeNull()
        ->and($faltante['monto'])->toBe('64.00')
        ->and($faltante['tipo'])->toBe('faltante');

    // Bóveda: recibió 12,300.00.
    $bovedas = exigir($api->como($e['coordinadora'], $emp)->get('caja/bovedas'), 200, 'bóvedas');
    expect(collect($bovedas)->firstWhere('uuid', $e['boveda_uuid'])['saldo_efectivo'] ?? null)->toBe('12300.00');

    // Depósito a banco desde la bóveda (contrapartida Bancos 1.1.02) y conciliación con el estado de cuenta.
    $dep = exigir($api->post('caja/entregas/'.$entregaUuid.'/depositar', [
        'cuenta_contrapartida' => '1.1.02', 'cuenta_bancaria_uuid' => $e['cuenta_bancaria_uuid'], 'referencia' => 'DEP-'.$entregaUuid,
    ]), [200, 201], 'depósito de la bóveda');
    $mov = exigir($api->como($e['tesorero'], $emp)->post('tesoreria/movimientos', [
        'cuenta' => $e['cuenta_bancaria_uuid'], 'fecha_operacion' => '2026-03-09', 'fecha_valor' => '2026-03-09', 'abono' => '12300.00',
        'referencia' => 'DEP-'.$entregaUuid, 'concepto' => 'DEPOSITO EN EFECTIVO',
    ]), 201, 'movimiento bancario del depósito');
    expect($dep['destino'])->toBe('deposito_bancario')->and($dep['destino_referencia_uuid'])->toBeString();
    // El depósito de la bóveda es operación conciliable (Caja → Tesorería): la conciliación automática lo
    // empareja con el abono del estado de cuenta por monto y referencia.
    $auto = exigir($api->post('tesoreria/conciliaciones/automatica', ['cuenta' => $e['cuenta_bancaria_uuid'], 'desde' => '2026-03-01', 'hasta' => '2026-03-31']), [200, 201], 'conciliación automática');
    expect($auto['conciliaciones'])->toBe(1)->and($auto['pendientes'])->toBe(0);

    // Nueva apertura de la misma caja (ciclo 2) después del cierre: permitida.
    $nueva = exigir($api->como($e['cajero'], $emp)->post('caja/cajas/'.$e['caja_uuid'].'/sesiones', ['conteo' => []]), 201, 'reapertura');
    expect($nueva['numero_ciclo'] ?? null)->toBe(2);

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
