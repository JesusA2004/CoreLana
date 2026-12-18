<?php

/*
| Prueba integral (e): baja de colaborador por la API pública.
| Traspaso de cartera del gestor que se va → baja del usuario → login rechazado.
| También: liga colaborador↔usuario por API (la baja en Personas propaga a Seguridad y Créditos), atención de
| las sesiones de caja abiertas del usuario (ADR 0006: nunca se pierde efectivo) y traspaso obligatorio.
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

it('traspasa la cartera del gestor, lo da de baja y su login queda rechazado', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCampoApi($api, $e);
    originarApi($api, $e, 'Ana Mora Silva', ['ruta_uuid' => $e['ruta_uuid']]);
    prepararCajaApi($api, $e);
    $d = desembolsarEfectivoApi($api, $e, 'ORI26S0001');
    $cu = $d['desembolso']['credito_uuid'];
    expect(exigir($api->como($e['admin'], $emp)->get("creditos/{$cu}"), 200, 'crédito')['gestor_uuid'])->toBe($e['gestor']->uuid);

    // Traspaso de toda la cartera del gestor al volante: lo crea el supervisor, lo autoriza y ejecuta otra persona.
    $t = exigir($api->como($e['gerente'], $emp)->post('creditos/traspasos', [
        'criterio' => 'todos', 'sucursal' => $e['sucursal_uuid'], 'origen_usuario' => $e['gestor']->uuid, 'destino_usuario' => $e['volante']->uuid,
        'tipo_motivo' => 'baja_colaborador', 'motivo' => 'Baja del gestor titular',
    ]), 201, 'traspaso');
    exigir($api->post('creditos/traspasos/'.$t['uuid'].'/validar'), [200, 201], 'validar traspaso');
    exigir($api->como($e['admin'], $emp)->post('creditos/traspasos/'.$t['uuid'].'/autorizar'), [200, 201], 'autorizar traspaso');
    exigir($api->post('creditos/traspasos/'.$t['uuid'].'/ejecutar'), [200, 201, 202], 'ejecutar traspaso');
    $tf = exigir($api->get('creditos/traspasos/'.$t['uuid']), 200, 'traspaso ejecutado');
    expect($tf['estado'])->toBe('ejecutado');
    expect(exigir($api->get("creditos/{$cu}"), 200, 'crédito')['gestor_uuid'])->toBe($e['volante']->uuid);

    // El gestor opera con su token antes de la baja.
    expect($api->como($e['gestor'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid'])->status())->toBe(200);
    $login = fn () => $this->postJson('/api/v1/autenticacion/token', [
        'correo' => $e['gestor']->email, 'contrasena' => 'password', 'empresa' => $emp->uuid,
        'dispositivo' => ['identificador' => 'baja-'.idem(), 'plataforma' => 'android', 'nombre' => 'Equipo baja'],
    ]);
    $this->app['auth']->forgetGuards();
    expect($login()->status())->toBe(201);

    // Baja del usuario (Seguridad).
    exigir($api->como($e['admin'], $emp)->post('seguridad/usuarios/'.$e['gestor']->uuid.'/baja', ['motivo' => 'Renuncia voluntaria']), [200, 201], 'baja');

    // El token emitido antes de la baja ya no sirve y un nuevo login se rechaza.
    expect($api->como($e['gestor'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid'])->status())->toBe(401);
    $this->app['auth']->forgetGuards();
    $r = $login();
    expect($r->status())->toBeIn([401, 403, 422])->and($r->status())->not->toBe(201);

    // Su sesión de caja abierta sin movimientos ni efectivo se cancela (la caja queda libre).
    relevarOutbox();
    $ses = exigir($api->como($e['admin'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid']), 200, 'sesión del gestor');
    expect($ses['estado'])->toBe('cancelada');

    expect(eventosConError())->toBe([]);
});

it('exige el traspaso de cartera antes de completar la baja y, si se confirma, la deja pendiente', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCampoApi($api, $e);
    // Solicitud con ruta y SIN gestor: la cartera es del titular de la ruta (no del ejecutivo que capturó).
    originarApi($api, $e, 'Rosa Luna Díaz', ['ruta_uuid' => $e['ruta_uuid'], 'gestor' => null]);
    prepararCajaApi($api, $e);
    $d = desembolsarEfectivoApi($api, $e, 'ORI26S0001');
    $cu = $d['desembolso']['credito_uuid'];
    expect(exigir($api->como($e['admin'], $emp)->get("creditos/{$cu}"), 200, 'crédito')['gestor_uuid'])->toBe($e['gestor']->uuid);

    // Sin traspaso, la baja se detiene con un mensaje claro y el número de créditos pendientes.
    $r = $api->post('seguridad/usuarios/'.$e['gestor']->uuid.'/baja', ['motivo' => 'Renuncia voluntaria']);
    expect($r->status())->toBe(409)
        ->and($r->json('error.codigo'))->toBe('seguridad.cartera_pendiente_de_traspaso')
        ->and($r->json('error.detalles.creditos_asignados'))->toBe(1)
        ->and($r->json('error.mensaje'))->toContain('traspasa su cartera');
    expect($api->como($e['gestor'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid'])->status())->toBe(200);

    // Confirmando, la baja procede y la cartera queda pendiente de traspaso.
    $baja = exigir($api->como($e['admin'], $emp)->post('seguridad/usuarios/'.$e['gestor']->uuid.'/baja', ['motivo' => 'Renuncia voluntaria', 'dejar_cartera_pendiente' => true]), 200, 'baja con cartera pendiente');
    expect($baja['cartera_pendiente_de_traspaso'])->toBe(1);
    relevarOutbox();
    $pendientes = exigir($api->get('creditos/cartera/pendiente-traspaso'), 200, 'cartera pendiente');
    expect(collect($pendientes)->pluck('credito_uuid')->all())->toContain($cu);

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});

it('liga colaborador y usuario por API para que la baja de Personas propague a Seguridad y Créditos', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCampoApi($api, $e);
    originarApi($api, $e, 'Ana Mora Silva', ['ruta_uuid' => $e['ruta_uuid']]);
    prepararCajaApi($api, $e);
    desembolsarEfectivoApi($api, $e, 'ORI26S0001');

    // Alta del colaborador ligado a la cuenta del gestor y a su sucursal.
    $api->como($e['admin'], $emp);
    $persona = exigir($api->postSin('personas', ['tipo' => 'fisica', 'nombres' => 'Gestor', 'primer_apellido' => 'Titular', 'fecha_nacimiento' => '1990-01-15']), 201, 'persona del gestor');
    $col = exigir($api->postSin('colaboradores', [
        'persona_uuid' => $persona['uuid'], 'numero_empleado' => 'EMP-001', 'usuario_uuid' => $e['gestor']->uuid, 'sucursal_uuid' => $e['sucursal_uuid'],
    ]), 201, 'colaborador');
    expect($col['usuario_uuid'])->toBe($e['gestor']->uuid)->and($col['sucursal_uuid'])->toBe($e['sucursal_uuid']);
    // Una cuenta se liga a un solo colaborador.
    $otra = exigir($api->postSin('personas', ['tipo' => 'fisica', 'nombres' => 'Otra', 'primer_apellido' => 'Persona', 'fecha_nacimiento' => '1991-01-15']), 201, 'otra persona');
    $dup = $api->postSin('colaboradores', ['persona_uuid' => $otra['uuid'], 'numero_empleado' => 'EMP-002', 'usuario_uuid' => $e['gestor']->uuid]);
    expect($dup->status())->toBe(422)->and($dup->json('error.mensaje'))->toContain('ya está ligado a otro colaborador');

    // La baja en Personas también exige el traspaso; confirmada, propaga a Seguridad (accesos) y Créditos (cartera).
    $sinConfirmar = $api->postSin('colaboradores/'.$col['uuid'].'/baja', ['fecha_baja' => '2026-03-02', 'motivo' => 'Renuncia voluntaria']);
    expect($sinConfirmar->status())->toBe(409);
    exigir($api->postSin('colaboradores/'.$col['uuid'].'/baja', ['fecha_baja' => '2026-03-02', 'motivo' => 'Renuncia voluntaria', 'dejar_cartera_pendiente' => true]), 200, 'baja de colaborador');
    relevarOutbox();

    expect($api->como($e['gestor'], $emp)->get('caja/sesiones/'.$e['sesion_gestor_uuid'])->status())->toBe(401);
    $api->como($e['admin'], $emp);
    expect(collect(exigir($api->get('creditos/cartera/pendiente-traspaso'), 200, 'cartera pendiente'))->pluck('usuario_uuid')->unique()->values()->all())
        ->toBe([$e['gestor']->uuid]);
    expect(exigir($api->get('caja/sesiones/'.$e['sesion_gestor_uuid']), 200, 'sesión')['estado'])->toBe('cancelada');

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});

it('retiene la sesión con efectivo del usuario dado de baja hasta que el gerente la cuenta, entrega y cierra', function () {
    $api = $this->api;
    $e = escenarioEmpresa($this, $api);
    $emp = $e['empresa'];
    prepararCajaApi($api, $e); // la sesión del cajero tiene el fondeo de 20,000.00

    exigir($api->como($e['admin'], $emp)->post('seguridad/usuarios/'.$e['cajero']->uuid.'/baja', ['motivo' => 'Baja administrativa']), 200, 'baja del cajero');
    relevarOutbox();

    // Nunca se pierde efectivo: la sesión queda en corte (sin operaciones normales) con su saldo intacto.
    $ses = exigir($api->como($e['gerente'], $emp)->get('caja/sesiones/'.$e['sesion_caja_uuid']), 200, 'sesión del cajero');
    expect($ses['estado'])->toBe('en_corte')->and($ses['saldos']['efectivo_esperado'])->toBe('20000.00');

    // El gerente cuenta y entrega a la coordinadora; la coordinadora recibe y la sesión se cierra.
    $cierre = exigir($api->post('caja/sesiones/'.$e['sesion_caja_uuid'].'/cerrar', [
        'conteo' => conteo('20000.00'), 'coordinadora_uuid' => $e['coordinadora']->uuid, 'observaciones' => 'Cierre por baja del cajero',
    ]), [200, 201], 'cierre por el gerente');
    expect($cierre['estado'])->toBe('pendiente_entrega')->and($cierre['entrega']['monto'])->toBe('20000.00');
    exigir($api->como($e['coordinadora'], $emp)->post('caja/entregas/'.$cierre['entrega']['uuid'].'/recibir', [
        'conteo' => conteo('20000.00'), 'caja_resguardo_uuid' => $e['boveda_uuid'],
    ]), [200, 201], 'recepción');
    expect(exigir($api->como($e['gerente'], $emp)->get('caja/sesiones/'.$e['sesion_caja_uuid']), 200, 'sesión')['estado'])->toBe('cerrada');

    relevarOutbox();
    expect(eventosConError())->toBe([]);
});
