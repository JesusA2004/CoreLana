<?php

/*
| Prueba integral (f): aislamiento multiempresa por la API pública.
| La empresa B (con su administrador, todos los permisos en B) no ve ni toca datos de A en ningún endpoint
| usado por los flujos integrales: 404/403/422 al leer o escribir por uuid, y los listados de B no contienen nada de A.
| Archivos y llaves de caché llevan el uuid/id de la empresa.
*/

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    Carbon::setTestNow('2026-03-02 10:00:00');
    Storage::fake((string) config('documentos.disco', 'local'));
    Storage::fake('reportes');
    $this->api = new ClienteApiIntegral($this);
    compartirConexionReportes();
});

afterEach(fn () => Carbon::setTestNow());

it('la empresa B no ve ni modifica datos de la empresa A', function () {
    $api = $this->api;
    $a = escenarioEmpresa($this, $api);
    prepararCampoApi($api, $a);
    $o = originarApi($api, $a, 'Elena Campos Ruiz', ['ruta_uuid' => $a['ruta_uuid']]);
    prepararCajaApi($api, $a);
    $d = desembolsarEfectivoApi($api, $a, 'ORI26S0001');
    $cu = $d['desembolso']['credito_uuid'];
    Carbon::setTestNow('2026-03-09 11:00:00');
    $pago = exigir($api->como($a['cajero'], $a['empresa'])->post('pagos/caja', ['credito_uuid' => $cu, 'monto' => '2514.44', 'caja_uuid' => $a['caja_uuid']]), [200, 201], 'cobro en A');
    $pagoUuid = $pago['pago']['uuid'] ?? $pago['uuid'] ?? $pago['pago_uuid'] ?? throw new LogicException(json_encode($pago));

    relevarOutbox();
    $polizaA = exigir($api->como($a['contador'], $a['empresa'])->get('contabilidad/polizas?por_pagina=1'), 200, 'pólizas A')[0]['uuid'];

    // Lecturas por uuid de A. Control positivo: el administrador de A obtiene 200 en CADA ruta (así un 404 de B
    // no puede deberse a una ruta inexistente o mal escrita).
    $lecturas = [
        "creditos/{$cu}", "creditos/{$cu}/calendario", "creditos/{$cu}/cotizacion-liquidacion?fecha=2026-03-09",
        'originacion/solicitudes/'.$o['solicitud'], 'originacion/prospectos/'.$o['prospecto'],
        'personas/'.$o['persona'], 'clientes/'.$o['cliente'],
        'desembolsos/solicitudes/'.$d['solicitud_desembolso']['uuid'], 'desembolsos/'.$d['desembolso']['desembolso_uuid'],
        "pagos/{$pagoUuid}", 'caja/cajas/'.$a['caja_uuid'], 'caja/sesiones/'.$a['sesion_caja_uuid'],
        'caja/sesiones/'.$a['sesion_caja_uuid'].'/movimientos', 'tesoreria/cuentas-bancarias/'.$a['cuenta_bancaria_uuid'],
        'rutas/'.$a['ruta_uuid'], 'productos/'.$a['producto_uuid'], 'organizacion/sucursales/'.$a['sucursal_uuid'],
        'contabilidad/polizas/'.$polizaA,
    ];
    $api->como($a['admin'], $a['empresa']);
    foreach ($lecturas as $ruta) {
        expect($api->get($ruta)->status())->toBe(200, "Control positivo: GET {$ruta} como admin de A");
    }

    ['empresa' => $empB, 'admin' => $adminB] = plataformaEmpresa('Financiera B');
    $api->como($adminB, $empB);

    // Desde B ⇒ 404 (o 403); nunca 200.
    foreach ($lecturas as $ruta) {
        $r = $api->get($ruta);
        expect($r->status())->toBeIn([403, 404], "GET {$ruta} devolvió {$r->status()}");
        expect((string) $r->getContent())->not->toContain('ORI26S0001');
    }

    // Escrituras sobre recursos de A desde B ⇒ rechazadas (404/403/422) y sin efecto. La ruta debe existir (POST registrado).
    $escrituras = [
        ['pagos/caja', ['credito_uuid' => $cu, 'monto' => '100.00', 'caja_uuid' => $a['caja_uuid']]],
        ['caja/sesiones/'.$a['sesion_caja_uuid'].'/cerrar', ['conteo' => [], 'coordinadora_uuid' => $a['coordinadora']->uuid]],
        ['caja/cajas/'.$a['caja_uuid'].'/sesiones', ['conteo' => []]],
        ['desembolsos/solicitudes/'.$d['solicitud_desembolso']['uuid'].'/autorizar', ['comentario' => 'x']],
        ['originacion/solicitudes/'.$o['solicitud'].'/cancelar', ['motivo' => 'Intento cruzado']],
        ['creditos/traspasos', ['criterio' => 'seleccion', 'creditos' => [$cu], 'destino_usuario' => $adminB->uuid, 'motivo' => 'Intento cruzado']],
        ['tesoreria/movimientos', ['cuenta' => $a['cuenta_bancaria_uuid'], 'fecha_operacion' => '2026-03-09', 'abono' => '1.00', 'concepto' => 'x']],
    ];
    $rutas = app('router')->getRoutes();
    foreach ($escrituras as [$ruta]) {
        $rutas->match(Request::create('/api/v1/'.$ruta, 'POST')); // lanza NotFoundHttpException si no existe
    }
    foreach ($escrituras as [$ruta, $cuerpo]) {
        $r = $api->post($ruta, $cuerpo);
        expect($r->status())->toBeIn([403, 404, 422], "POST {$ruta} devolvió {$r->status()}: ".$r->getContent());
    }

    // Listados de B: vacíos de datos de A.
    foreach (['creditos', 'pagos', 'originacion/solicitudes', 'desembolsos/solicitudes', 'caja/cajas', 'clientes', 'personas', 'rutas', 'productos', 'reportes/cortes'] as $ruta) {
        $r = $api->get($ruta);
        expect($r->status())->toBeIn([200, 403], "GET {$ruta}");
        $cuerpo = (string) $r->getContent();
        foreach ([$cu, $o['cliente'], $a['caja_uuid'], $a['ruta_uuid'], $a['producto_uuid'], 'ORI26S0001'] as $marca) {
            expect($cuerpo)->not->toContain($marca);
        }
    }

    // A sigue intacta: saldo tras el cobro 10,057.77 − 2,514.44 = 7,543.33 y la sesión abierta.
    expect(exigir($api->como($a['admin'], $a['empresa'])->get("creditos/{$cu}"), 200, 'crédito A')['saldo']['saldo_total'])->toBe('7543.33');
    expect(exigir($api->get('caja/sesiones/'.$a['sesion_caja_uuid']), 200, 'sesión A')['estado'])->toBe('abierta');

    // Un usuario de A no obtiene token para B.
    $this->app['auth']->forgetGuards();
    $r = $this->postJson('/api/v1/autenticacion/token', ['correo' => $a['cajero']->email, 'contrasena' => 'password', 'empresa' => $empB->uuid,
        'dispositivo' => ['identificador' => 'cruzado-'.idem(), 'plataforma' => 'android', 'nombre' => 'x']]);
    expect($r->status())->not->toBe(201);

    // Archivos y caché con espacio de nombres por empresa.
    $disco = (string) config('documentos.disco', 'local');
    foreach (Storage::disk($disco)->allFiles() as $archivo) {
        expect($archivo)->toStartWith('empresas/'.$a['empresa']->uuid.'/');
    }
    // Contrato PDF (Originación) y recibo PDF (Pagos) de A, ambos bajo empresas/{uuid A}/.
    expect(Storage::disk($disco)->allFiles())->toHaveCount(2);
    // Llaves de caché: en pruebas CACHE_STORE=array (no observable por API); sin filas en la tabla cache.
    expect(DB::table('cache')->count())->toBe(0);
});
