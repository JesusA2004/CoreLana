<?php

use App\Dominios\Sincronizacion\Permisos as PS;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    $e = sinEscenario();
    [$this->empresa, $this->sucursal, $this->gestor, $this->ruta, $this->supervisor] = [$e['empresa'], $e['sucursal'], $e['gestor'], $e['ruta'], $e['supervisor']];
    $this->h = sinEncabezados($this->gestor, $this->empresa);
});

function sinSubir($t, array $ops, ?array $h = null)
{
    olvidarAutenticacion();

    return $t->withHeaders($h ?? $t->h)->postJson('/api/v1/sincronizacion/operaciones', ['lote_uuid' => (string) Str::uuid7(), 'operaciones' => $ops]);
}

it('persiste y aplica una visita; un reenvío por acuse perdido devuelve el mismo resultado sin doble aplicación', function () {
    $op = sinOp('visita', sinCargaVisita($this->ruta));

    $r1 = sinSubir($this, [$op])->assertOk();
    expect($r1->json('data.0.estado'))->toBe('aplicada')
        ->and($r1->json('data.0.repetida'))->toBeFalse()
        ->and($r1->json('data.0.referencias.visita_uuid'))->toBe($op['uuid_cliente']);

    // El acuse se perdió: el dispositivo reenvía 3 veces lo mismo.
    foreach (range(1, 3) as $_) {
        $r = sinSubir($this, [$op])->assertOk();
        expect($r->json('data.0.estado'))->toBe('aplicada')
            ->and($r->json('data.0.repetida'))->toBeTrue()
            ->and($r->json('data.0.servidor_uuid'))->toBe($r1->json('data.0.servidor_uuid'));
    }

    expect(DB::table('operaciones_offline')->count())->toBe(1)
        ->and(DB::table('visitas_campo')->count())->toBe(1)
        ->and(DB::table('intentos_operacion_offline')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'sincronizacion.operacion_aplicada')->count())->toBe(1);

    // Consulta de estado (acuse perdido).
    olvidarAutenticacion();
    $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/operaciones/estado?uuids='.$op['uuid_cliente'].','.Str::uuid7())
        ->assertOk()->assertJsonPath('data.0.estado', 'aplicada')->assertJsonPath('data.1.estado', 'desconocida');
});

it('en un lote con operaciones defectuosas conserva todas: aplica las buenas y deja las demás en revisión', function () {
    $buena = sinOp('visita', sinCargaVisita($this->ruta));
    $refInexistente = sinOp('visita', sinCargaVisita($this->ruta, ['cliente_uuid' => (string) Str::uuid7()]));
    $cargaInvalida = sinOp('visita', ['ruta_uuid' => $this->ruta->uuid]);
    $desconocida = sinOp('tipo_futuro', ['monto' => '150.00', 'credito_uuid' => (string) Str::uuid7()]);
    $falla = sinOp('prueba_falla', []);
    $sinTipo = ['uuid_cliente' => (string) Str::uuid7(), 'capturado_en' => now()->toIso8601String(), 'carga' => []];

    $r = sinSubir($this, [$buena, $refInexistente, $cargaInvalida, $desconocida, $falla, $sinTipo])->assertOk();

    expect(array_column($r->json('data'), 'estado'))->toBe(['aplicada', 'en_revision', 'en_revision', 'en_revision', 'en_revision', 'rechazada_formato'])
        ->and($r->json('data.1.observaciones.0.codigo'))->toBe('referencia_inexistente')
        ->and($r->json('data.2.observaciones.0.codigo'))->toBe('carga_invalida')
        ->and($r->json('data.3.observaciones.0.codigo'))->toBe('tipo_desconocido')
        ->and($r->json('data.4.observaciones.0.codigo'))->toBe('error_aplicacion');

    // Nada se perdió: 5 persistidas (la sin tipo no tiene llave válida y el dispositivo la conserva).
    expect(DB::table('operaciones_offline')->count())->toBe(5);

    // El efecto parcial del manejador que falló se revirtió (savepoint) y el error quedó registrado.
    expect(DB::table('configuraciones')->where('clave', 'prueba.efecto_parcial')->exists())->toBeFalse()
        ->and(sinOperacion($falla['uuid_cliente'])->ultimo_error)->toContain('Fallo simulado del manejador');

    // Alerta a supervisores por cada operación en revisión, con el supervisor de la sucursal como destinatario.
    $alertas = DB::table('eventos_outbox')->where('tipo', 'sincronizacion.operacion_en_revision')->get();
    expect($alertas)->toHaveCount(4);
    $carga = json_decode((string) $alertas->first()->carga, true);
    expect($carga['destinatarios']['supervisores'])->toBe([$this->supervisor->uuid])
        ->and($carga['sucursal_uuid'])->toBe($this->sucursal->uuid);
});

it('ninguna operación se pierde tras N reintentos con fallas técnicas; se aplica una sola vez', function () {
    ManejadorPruebaIntermitente::$fallasRestantes = 3;
    ManejadorPruebaIntermitente::$aplicaciones = 0;
    $op = sinOp('prueba_intermitente', ['monto' => '100.00']);

    foreach (range(1, 3) as $intento) {
        $r = sinSubir($this, [$op])->assertOk();
        expect($r->json('data.0.estado'))->toBe('recibida');
        expect((int) sinOperacion($op['uuid_cliente'])->intentos)->toBe($intento);
    }

    // Cuarto envío: la base ya responde y se aplica.
    sinSubir($this, [$op])->assertOk()->assertJsonPath('data.0.estado', 'aplicada');
    // Reenvíos posteriores no re-aplican.
    sinSubir($this, [$op])->assertOk()->assertJsonPath('data.0.estado', 'aplicada');
    sinSubir($this, [$op])->assertOk()->assertJsonPath('data.0.repetida', true);

    expect(ManejadorPruebaIntermitente::$aplicaciones)->toBe(1)
        ->and(DB::table('operaciones_offline')->count())->toBe(1)
        ->and(DB::table('intentos_operacion_offline')->where('resultado', 'error')->count())->toBe(3);
});

it('al llegar al máximo de intentos técnicos pasa a revisión y el reprocesar del supervisor la aplica', function () {
    DB::table('configuraciones')->insert(['empresa_id' => $this->empresa->id, 'clave' => 'sincronizacion.operacion.max_intentos', 'tipo' => 'entero', 'valor' => '2', 'created_at' => now(), 'updated_at' => now()]);
    ManejadorPruebaIntermitente::$fallasRestantes = 2;
    $op = sinOp('prueba_intermitente', ['monto' => '100.00']);

    sinSubir($this, [$op])->assertJsonPath('data.0.estado', 'recibida');
    sinSubir($this, [$op])->assertJsonPath('data.0.estado', 'en_revision')->assertJsonPath('data.0.observaciones.0.codigo', 'fallo_tecnico_reiterado');

    $uuid = sinOperacion($op['uuid_cliente'])->uuid;
    olvidarAutenticacion();
    $hs = sinEncabezados($this->supervisor, $this->empresa);
    $this->withHeaders($hs)->postJson("/api/v1/sincronizacion/revisiones/{$uuid}/resolver", ['accion' => 'reprocesar', 'motivo' => 'Base restablecida'])
        ->assertOk()->assertJsonPath('data.estado', 'aplicada');
});

it('maneja la llegada en desorden: aplica por secuencia dentro del lote y observa predecesoras pendientes', function () {
    $agr = 'credito:'.Str::uuid7();
    $base = CarbonImmutable::now()->subHour();
    $op1 = sinOp('prueba_orden', [], ['agrupador' => $agr, 'secuencia' => 1, 'capturado_en' => $base->toIso8601String()]);
    $op2 = sinOp('prueba_orden', [], ['agrupador' => $agr, 'secuencia' => 2, 'capturado_en' => $base->addMinutes(5)->toIso8601String()]);
    $op3 = sinOp('pago', ['monto' => '50.00'], ['agrupador' => $agr, 'secuencia' => 3, 'capturado_en' => $base->addMinutes(9)->toIso8601String()]);
    $op4 = sinOp('prueba_orden', [], ['agrupador' => $agr, 'secuencia' => 4, 'capturado_en' => $base->addMinutes(12)->toIso8601String()]);
    $op5 = sinOp('prueba_orden', [], ['agrupador' => 'credito:otro', 'secuencia' => 5, 'capturado_en' => $base->addMinutes(13)->toIso8601String()]);

    // Mismo lote en desorden: se aplican por secuencia 1, 2.
    sinSubir($this, [$op2, $op1])->assertOk();
    expect(ManejadorPruebaOrden::$orden)->toBe([1, 2]);

    // La 3 (pago con carga incompleta) queda en revisión; la 4 del mismo crédito se aplica con observación de orden.
    sinSubir($this, [$op4, $op3])->assertOk()
        ->assertJsonPath('data.1.estado', 'en_revision')
        ->assertJsonPath('data.0.estado', 'aplicada_con_observacion')
        ->assertJsonPath('data.0.observaciones.0.codigo', 'predecesoras_pendientes');
    // Otro agrupador no se ve afectado.
    sinSubir($this, [$op5])->assertJsonPath('data.0.estado', 'aplicada');
});

it('guarda el desfase de reloj y observa operaciones con hora de captura futura', function () {
    olvidarAutenticacion();
    $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/inicio', [
        'version_app' => '1.0.0', 'reloj_dispositivo' => CarbonImmutable::now()->subMinutes(20)->toIso8601String(),
    ])->assertOk()->assertJsonPath('data.desfase_reloj_segundos', 1200)->assertJsonPath('data.reloj_desfasado', true);

    // Reloj adelantado 2 h: la captura parece futura.
    $op = sinOp('prueba_orden', [], ['capturado_en' => CarbonImmutable::now()->addHours(2)->toIso8601String()]);
    sinSubir($this, [$op])->assertJsonPath('data.0.estado', 'aplicada_con_observacion')
        ->assertJsonPath('data.0.observaciones.0.codigo', 'reloj_desfasado');
    expect((int) sinOperacion($op['uuid_cliente'])->desfase_reloj_segundos)->toBe(1200);
});

it('un uuid_cliente reutilizado con otro contenido conserva la original y lo marca como conflicto', function () {
    $op = sinOp('prueba_orden', ['monto' => '10.00']);
    sinSubir($this, [$op])->assertJsonPath('data.0.estado', 'aplicada');

    $alterada = $op;
    $alterada['carga'] = ['monto' => '99.00'];
    $r = sinSubir($this, [$alterada])->assertOk();
    expect($r->json('data.0.conflicto.codigo'))->toBe('uuid_reutilizado')->and($r->json('data.0.estado'))->toBe('aplicada');
    expect(json_decode((string) sinOperacion($op['uuid_cliente'])->carga, true))->toBe(['monto' => '10.00'])
        ->and(DB::table('intentos_operacion_offline')->where('resultado', 'conflicto')->count())->toBe(1);
});

it('la carga y los datos de captura son inmutables, nunca se borra y las transiciones se validan en PostgreSQL', function () {
    $op = sinOp('prueba_orden', ['monto' => '10.00']);
    sinSubir($this, [$op]);
    $id = sinOperacion($op['uuid_cliente'])->id;

    expect(fn () => DB::transaction(fn () => DB::update("UPDATE operaciones_offline SET carga = '{\"monto\":\"1\"}'::jsonb WHERE id = ?", [$id])))
        ->toThrow(QueryException::class, 'inmutables');
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE operaciones_offline SET capturado_en = now() WHERE id = ?', [$id])))
        ->toThrow(QueryException::class, 'inmutables');
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE operaciones_offline SET estado = 'recibida' WHERE id = ?", [$id])))
        ->toThrow(QueryException::class, 'transición no permitida');
    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM operaciones_offline WHERE id = ?', [$id])))
        ->toThrow(QueryException::class, 'nunca se elimina');
    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM intentos_operacion_offline')))
        ->toThrow(QueryException::class, 'inmutable');
});

it('un dispositivo revocado recibe 401, no se registra la operación y queda el intento auditado sin carga', function () {
    $dispositivo = sinDispositivo($this->gestor);
    DB::table('dispositivos')->where('id', $dispositivo->id)->update(['estado' => 'revocado', 'revocado_en' => now()]);
    $op = sinOp('visita', sinCargaVisita($this->ruta, ['notas' => 'dato sensible']));

    sinSubir($this, [$op])->assertStatus(401)->assertJsonPath('error.codigo', 'dispositivo_no_autorizado');
    // Reintento con el token ya borrado.
    sinSubir($this, [$op])->assertStatus(401);

    expect(DB::table('operaciones_offline')->count())->toBe(0);
    $intentos = DB::table('intentos_rechazados_sincronizacion')->orderBy('id')->get();
    expect($intentos)->toHaveCount(2)
        ->and((int) $intentos[0]->dispositivo_id)->toBe($dispositivo->id)
        ->and((int) $intentos[0]->empresa_id)->toBe($this->empresa->id)
        ->and((int) $intentos[0]->operaciones_en_lote)->toBe(1)
        ->and($intentos[0]->codigo)->toBe('dispositivo_no_autorizado')
        ->and($intentos[1]->token_id)->toBeNull()
        ->and($intentos[1]->huella_token)->toBe($intentos[0]->huella_token)
        ->and(json_encode($intentos))->not->toContain('dato sensible');
});

it('exige permisos: sin operar_offline responde 403 (registrado) y nadie resuelve sus propias operaciones', function () {
    $sinPermiso = usuarioConPermisos($this->empresa, [PS::SINCRONIZAR_PROPIO], $this->sucursal);
    sinSubir($this, [sinOp('prueba_orden', [])], sinEncabezados($sinPermiso, $this->empresa))->assertForbidden();
    expect(DB::table('intentos_rechazados_sincronizacion')->where('estado_http', 403)->count())->toBe(1);

    // El supervisor sube una operación propia que queda en revisión: no puede resolverla él mismo.
    $hs = sinEncabezados($this->supervisor, $this->empresa);
    $op = sinOp('desconocido_x', []);
    sinSubir($this, [$op], $hs)->assertJsonPath('data.0.estado', 'en_revision');
    $uuid = sinOperacion($op['uuid_cliente'])->uuid;
    olvidarAutenticacion();
    $this->withHeaders($hs)->postJson("/api/v1/sincronizacion/revisiones/{$uuid}/resolver", ['accion' => 'resolver', 'motivo' => 'Revisado'])
        ->assertForbidden();
    expect(sinOperacion($op['uuid_cliente'])->estado)->toBe('en_revision');

    // El gestor no ve el panel de revisiones.
    olvidarAutenticacion();
    $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/revisiones')->assertForbidden();
});

it('el supervisor lista, consulta y resuelve con motivo auditado las operaciones en revisión de su ámbito', function () {
    $op = sinOp('pago', ['monto' => '150.00']);
    sinSubir($this, [$op])->assertJsonPath('data.0.estado', 'en_revision');
    olvidarAutenticacion();
    $hs = sinEncabezados($this->supervisor, $this->empresa);

    $lista = $this->withHeaders($hs)->getJson('/api/v1/sincronizacion/revisiones?tipo=pago')->assertOk();
    expect($lista->json('data'))->toHaveCount(1)->and($lista->json('data.0.gestor_uuid'))->toBe($this->gestor->uuid);
    $uuid = $lista->json('data.0.uuid');

    olvidarAutenticacion();
    $this->withHeaders($hs)->getJson("/api/v1/sincronizacion/revisiones/{$uuid}")->assertOk()
        ->assertJsonPath('data.carga.monto', '150.00')->assertJsonPath('data.intentos_registrados.0.resultado', 'en_revision');

    olvidarAutenticacion();
    $this->withHeaders($hs)->postJson("/api/v1/sincronizacion/revisiones/{$uuid}/resolver", ['accion' => 'resolver', 'motivo' => 'Se capturó en caja de sucursal'])
        ->assertOk()->assertJsonPath('data.estado', 'resuelta')->assertJsonPath('data.resuelto_por_uuid', $this->supervisor->uuid);

    expect(DB::table('bitacoras_auditoria')->where('accion', 'sincronizacion.revision.resuelta')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'sincronizacion.revision_resuelta')->count())->toBe(1);

    // Ya no está en revisión: resolver de nuevo es 409.
    olvidarAutenticacion();
    $this->withHeaders($hs)->postJson("/api/v1/sincronizacion/revisiones/{$uuid}/resolver", ['accion' => 'resolver', 'motivo' => 'Otra vez'])
        ->assertStatus(409);

    // Estadísticas por gestor y día (2026-12-10 en America/Mexico_City).
    olvidarAutenticacion();
    $est = $this->withHeaders($hs)->getJson('/api/v1/sincronizacion/estadisticas?desde=2026-12-10&hasta=2026-12-10')->assertOk();
    expect($est->json('data.0.gestor_uuid'))->toBe($this->gestor->uuid)
        ->and($est->json('data.0.dia'))->toBe('2026-12-10')
        ->and($est->json('data.0.resueltas'))->toBe(1)
        ->and($est->json('data.0.latencia_promedio_segundos'))->toBe(1800);
});

it('aísla por empresa: otra empresa no ve el estado ni la revisión de operaciones ajenas', function () {
    $op = sinOp('pago', ['monto' => '1.00']);
    sinSubir($this, [$op]);
    $uuid = sinOperacion($op['uuid_cliente'])->uuid;

    $otra = sinEscenario();
    $hOtro = sinEncabezados($otra['gestor'], $otra['empresa']);
    olvidarAutenticacion();
    $this->withHeaders($hOtro)->getJson('/api/v1/sincronizacion/operaciones/estado?uuids='.$op['uuid_cliente'])
        ->assertOk()->assertJsonPath('data.0.estado', 'desconocida');

    olvidarAutenticacion();
    $this->withHeaders(sinEncabezados($otra['supervisor'], $otra['empresa']))->getJson("/api/v1/sincronizacion/revisiones/{$uuid}")->assertNotFound();

    // El mismo uuid_cliente en otra empresa/dispositivo es otra operación (no colisiona).
    sinSubir($this, [$op], $hOtro)->assertJsonPath('data.0.repetida', false);
    expect(DB::table('operaciones_offline')->count())->toBe(2);
});

it('aplica lotes grandes en la cola y responde recibida', function () {
    DB::table('configuraciones')->insert(['empresa_id' => $this->empresa->id, 'clave' => 'sincronizacion.lote.max_en_linea', 'tipo' => 'entero', 'valor' => '1', 'created_at' => now(), 'updated_at' => now()]);
    config(['queue.default' => 'database']);

    $r = sinSubir($this, [sinOp('prueba_orden', []), sinOp('prueba_orden', [])])->assertOk();
    expect(array_column($r->json('data'), 'estado'))->toBe(['recibida', 'recibida'])
        ->and(DB::table('jobs')->where('queue', 'sincronizacion')->count())->toBe(1);

    // El comando de reproceso (red de seguridad) las aplica.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
    $this->artisan('corelana:sincronizacion:reprocesar')->assertSuccessful();
    expect(DB::table('operaciones_offline')->where('estado', 'aplicada')->count())->toBe(2);
});
