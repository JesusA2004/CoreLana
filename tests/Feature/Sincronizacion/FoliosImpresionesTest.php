<?php

use App\Dominios\Sincronizacion\Permisos as PS;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    $e = sinEscenario();
    [$this->empresa, $this->sucursal, $this->gestor, $this->ruta, $this->supervisor] = [$e['empresa'], $e['sucursal'], $e['gestor'], $e['ruta'], $e['supervisor']];
    $this->h = sinEncabezados($this->gestor, $this->empresa);
});

function sinReservar($t, array $cuerpo = [], ?string $clave = null)
{
    olvidarAutenticacion();

    return $t->withHeaders($t->h + ['Idempotency-Key' => $clave ?? (string) Str::uuid7()])->postJson('/api/v1/sincronizacion/folios/reservar', $cuerpo);
}

function sinReportar($t, array $cuerpo)
{
    olvidarAutenticacion();

    return $t->withHeaders($t->h)->postJson('/api/v1/sincronizacion/folios/reportar', $cuerpo)->assertOk();
}

it('reserva bloques disjuntos y consecutivos por dispositivo, idempotente por Idempotency-Key', function () {
    $clave = (string) Str::uuid7();
    $b1 = sinReservar($this, ['cantidad' => 50], $clave)->assertCreated();
    sinReservar($this, ['cantidad' => 50], $clave)->assertOk()->assertJsonPath('data.uuid', $b1->json('data.uuid'));
    $b2 = sinReservar($this, ['cantidad' => 20])->assertCreated();

    $numero = (int) DB::table('dispositivos_sincronizacion')->value('numero_corto');
    $prefijo = 'T-'.strtoupper($this->sucursal->codigo).'-'.str_pad((string) $numero, 4, '0', STR_PAD_LEFT).'-';
    expect($b1->json('data.desde'))->toBe(1)->and($b1->json('data.hasta'))->toBe(50)
        ->and($b1->json('data.primer_folio'))->toBe($prefijo.'000001')
        ->and($b2->json('data.desde'))->toBe(51)->and($b2->json('data.hasta'))->toBe(70);

    // Máximo de bloques activos (2 por omisión): no se reserva un tercero hasta conciliar.
    sinReservar($this, ['cantidad' => 5])->assertStatus(409)->assertJsonPath('error.codigo', 'sincronizacion.bloques_activos_excedidos');
    sinReservar($this, ['serie' => 'otra'])->assertStatus(422);

    olvidarAutenticacion();
    $this->flushHeaders()->withHeaders($this->h)->postJson('/api/v1/sincronizacion/folios/reservar', [])->assertStatus(428);
});

it('concilia usados, anula los no usados al cerrar y jamás reutiliza un folio liberado', function () {
    $b1 = sinReservar($this, ['cantidad' => 10])->assertCreated();
    $op = (string) Str::uuid7();

    $r = sinReportar($this, ['bloque_uuid' => $b1->json('data.uuid'), 'cerrar' => true, 'usados' => [
        ['numero' => 1, 'tipo_comprobante' => 'pago', 'operacion_uuid_cliente' => $op],
        ['numero' => 2, 'tipo_comprobante' => 'pago'],
        ['numero' => 2, 'tipo_comprobante' => 'pago'],
        ['numero' => 99],
    ]]);
    expect(array_column($r->json('data.usados'), 'estado'))->toBe(['registrado', 'registrado', 'repetido', 'fuera_de_rango'])
        ->and($r->json('data.bloque.estado'))->toBe('cerrado')
        ->and($r->json('data.bloque.usados'))->toBe(2)
        ->and($r->json('data.bloque.anulados'))->toBe(8);

    // El mismo número con otra operación es conflicto (nunca se sobrescribe).
    $c = sinReportar($this, ['bloque_uuid' => $b1->json('data.uuid'), 'usados' => [['numero' => 1, 'operacion_uuid_cliente' => (string) Str::uuid7()]]]);
    expect($c->json('data.usados.0.estado'))->toBe('conflicto');

    // Uso que llega tarde (sincronización atrasada) después del cierre: se acepta y ajusta los anulados.
    $t = sinReportar($this, ['bloque_uuid' => $b1->json('data.uuid'), 'usados' => [['numero' => 3]]]);
    expect($t->json('data.usados.0.estado'))->toBe('registrado_posterior_al_cierre')
        ->and($t->json('data.bloque.usados'))->toBe(3)->and($t->json('data.bloque.anulados'))->toBe(7);

    // El siguiente bloque empieza después del liberado: 4..10 nunca se vuelven a entregar.
    $b2 = sinReservar($this, ['cantidad' => 10])->assertCreated();
    expect($b2->json('data.desde'))->toBe(11);

    // Refuerzo en PostgreSQL: rangos traslapados y modificación del rango se rechazan.
    $bloque = DB::table('bloques_folio_dispositivo')->orderBy('id')->first();
    expect(fn () => DB::transaction(fn () => DB::table('bloques_folio_dispositivo')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $bloque->empresa_id, 'dispositivo_id' => $bloque->dispositivo_id, 'usuario_id' => $bloque->usuario_id,
        'serie' => $bloque->serie, 'ambito' => $bloque->ambito, 'prefijo' => $bloque->prefijo, 'relleno' => 6, 'desde' => 5, 'hasta' => 12,
        'estado' => 'activo', 'reservado_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'bloques_folio_sin_traslape');
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE bloques_folio_dispositivo SET hasta = 5 WHERE id = ?', [$bloque->id])))
        ->toThrow(QueryException::class, 'inmutable');
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE bloques_folio_dispositivo SET estado = 'activo' WHERE id = ?", [$bloque->id])))
        ->toThrow(QueryException::class, 'no se reabre');
});

it('la bitácora de impresiones es idempotente, registra el uso del folio y distingue reimpresiones', function () {
    $b = sinReservar($this, ['cantidad' => 5])->assertCreated();
    $folio = $b->json('data.primer_folio');
    $original = ['uuid_cliente' => (string) Str::uuid7(), 'folio' => $folio, 'tipo_comprobante' => 'pago', 'numero_reimpresion' => 0, 'impreso_en' => now()->toIso8601String()];
    $reimpresion = ['uuid_cliente' => (string) Str::uuid7(), 'folio' => $folio, 'tipo_comprobante' => 'pago', 'numero_reimpresion' => 1, 'impreso_en' => now()->toIso8601String()];

    olvidarAutenticacion();
    $r1 = $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/impresiones', ['impresiones' => [$original, $reimpresion, ['folio' => 'x']]])->assertOk();
    expect(array_column($r1->json('data'), 'estado'))->toBe(['registrada', 'registrada', 'rechazada_formato']);

    olvidarAutenticacion();
    $r2 = $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/impresiones', ['impresiones' => [$original]])->assertOk();
    expect($r2->json('data.0.estado'))->toBe('repetida')->and($r2->json('data.0.servidor_uuid'))->toBe($r1->json('data.0.servidor_uuid'));

    expect(DB::table('bitacora_impresiones')->count())->toBe(2)
        ->and(DB::table('usos_folio_dispositivo')->count())->toBe(1)
        ->and((int) DB::table('bloques_folio_dispositivo')->value('usados'))->toBe(1);

    // También llega como operación offline "impresion_ticket" (misma bitácora, mismo uuid ⇒ no duplica).
    olvidarAutenticacion();
    $op = sinOp('impresion_ticket', $original);
    $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/operaciones', ['operaciones' => [$op]])->assertOk()
        ->assertJsonPath('data.0.estado', 'aplicada')->assertJsonPath('data.0.referencias.impresion_uuid', $r1->json('data.0.servidor_uuid'));
    expect(DB::table('bitacora_impresiones')->count())->toBe(2);

    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM bitacora_impresiones')))->toThrow(QueryException::class, 'inmutable');
});

it('aísla folios por dispositivo y empresa y exige permisos', function () {
    $b = sinReservar($this, ['cantidad' => 5])->assertCreated();

    $otra = sinEscenario();
    $this->h = sinEncabezados($otra['gestor'], $otra['empresa']);
    olvidarAutenticacion();
    $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/folios/reportar', ['bloque_uuid' => $b->json('data.uuid'), 'cerrar' => true])->assertNotFound();
    // En otra empresa la numeración es independiente.
    expect(sinReservar($this, ['cantidad' => 5])->assertCreated()->json('data.desde'))->toBe(1);

    $sinPermiso = usuarioConPermisos($this->empresa, [PS::SINCRONIZAR_PROPIO], $this->sucursal);
    $this->h = sinEncabezados($sinPermiso, $this->empresa);
    sinReservar($this, ['cantidad' => 5])->assertForbidden();
});

it('el administrador consulta y edita la configuración validada del protocolo', function () {
    $admin = usuarioConPermisos($this->empresa, [PS::CONFIGURACION_VER, PS::CONFIGURACION_EDITAR]);
    olvidarAutenticacion();
    $h = sinEncabezados($admin, $this->empresa);

    $datos = $this->withHeaders($h)->putJson('/api/v1/sincronizacion/configuracion', ['configuracion' => [
        'sincronizacion.lote.max_operaciones' => 50, 'sincronizacion.app.version_minima' => '1.4.0', 'sincronizacion.folios.series' => ['ticket', 'desembolso'],
    ]])->assertOk()->json('data');
    expect($datos['sincronizacion.lote.max_operaciones'])->toBe(50)
        ->and($datos['sincronizacion.app.version_minima'])->toBe('1.4.0')
        ->and($datos['sincronizacion.folios.series'])->toBe(['ticket', 'desembolso']);

    olvidarAutenticacion();
    $this->withHeaders($h)->putJson('/api/v1/sincronizacion/configuracion', ['configuracion' => ['sincronizacion.lote.max_operaciones' => 0]])->assertStatus(422);
    expect(DB::table('bitacoras_auditoria')->where('accion', 'organizacion.configuracion.editada')->count())->toBe(3);

    olvidarAutenticacion();
    $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/configuracion')->assertForbidden();
});
