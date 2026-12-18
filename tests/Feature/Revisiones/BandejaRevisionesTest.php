<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Modelos\HistorialCasoRevision;
use App\Dominios\Revisiones\Permisos as P;
use App\Dominios\Revisiones\Servicios\IndiceCasosRevision;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Bandeja de revisiones con una fuente de prueba en memoria y el Autorizador REAL (pila HTTP completa).
| Reloj fijo 2026-12-10 16:00 UTC. SLA de la fuente: 2 h (escalamiento a gerencia 2 h después del vencimiento).
*/

beforeEach(function () {
    Carbon::setTestNow('2026-12-10 16:00:00');
    FuentePruebaRevision::$registros = [];
    app()->tag([FuentePruebaRevision::class], FuenteCasosRevision::ETIQUETA);

    $this->empresa = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    $this->sucursal = Sucursal::factory()->create();
    $this->otraSucursal = Sucursal::factory()->create();

    $this->gestor = usuarioConPermisos($this->empresa, ['caja.efectivo.operar'], $this->sucursal);
    $this->supervisor = usuarioConPermisos($this->empresa, [P::BANDEJA_VER_SUCURSAL, P::CASO_TOMAR, P::CASO_RESOLVER, P::CASO_DESCARTAR, P::METRICAS_VER, P::BANDEJA_EXPORTAR], $this->sucursal);
    $this->ajeno = usuarioConPermisos($this->empresa, [P::BANDEJA_VER_SUCURSAL, P::CASO_TOMAR, P::CASO_RESOLVER], $this->otraSucursal);
    $this->mesa = usuarioConPermisos($this->empresa, [P::BANDEJA_VER_TODAS, P::CASO_ASIGNAR, P::SLA_VER, P::SLA_EDITAR, P::INDICE_CONCILIAR, P::METRICAS_VER]);
    $this->analista = usuarioConPermisos($this->empresa, [P::BANDEJA_VER_PROPIA, P::CASO_RESOLVER], $this->sucursal);
});

function revCaso(string $fuenteUuid): CasoRevision
{
    return CasoRevision::query()->where('fuente_uuid', $fuenteUuid)->sole();
}

function revConciliar(): array
{
    return app(IndiceCasosRevision::class)->conciliar(['prueba.pendiente']);
}

it('la conciliación crea, actualiza y cierra casos y es idempotente', function () {
    $a = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '150.00', 1);
    $b = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '80.00');

    expect(revConciliar()['prueba.pendiente'])->toMatchArray(['creado' => 2, 'cerrado' => 0]);
    $caso = revCaso($a);
    expect($caso->estado->value)->toBe('abierto')
        ->and((string) $caso->monto)->toBe('150.00')
        ->and($caso->generado_por)->toBe($this->gestor->id)
        ->and($caso->vence_en->toIso8601String())->toBe(Carbon::parse('2026-12-10 17:00:00')->toIso8601String());

    // Segunda ejecución: nada cambia (ni casos ni historial).
    $historial = HistorialCasoRevision::query()->count();
    expect(revConciliar()['prueba.pendiente'])->toMatchArray(['creado' => 0, 'actualizado' => 0, 'cerrado' => 0, 'sin_cambios' => 2])
        ->and(CasoRevision::query()->count())->toBe(2)
        ->and(HistorialCasoRevision::query()->count())->toBe($historial);

    // El dueño atiende B por su cuenta y cambia el monto de A: la conciliación cierra B y actualiza A.
    FuentePruebaRevision::$registros[$b]['pendiente'] = false;
    FuentePruebaRevision::$registros[$a]['monto'] = '175.50';
    expect(revConciliar()['prueba.pendiente'])->toMatchArray(['actualizado' => 1, 'cerrado' => 1]);
    expect(revCaso($b)->estado->value)->toBe('resuelto')->and(revCaso($b)->accion_resolucion)->toBe('resuelto_en_origen')
        ->and((string) revCaso($a)->monto)->toBe('175.50');

    // El origen vuelve a quedar pendiente: el caso se reabre (no se duplica).
    FuentePruebaRevision::$registros[$b]['pendiente'] = true;
    expect(revConciliar()['prueba.pendiente'])->toMatchArray(['reabierto' => 1, 'creado' => 0])
        ->and(revCaso($b)->estado->value)->toBe('abierto')
        ->and(CasoRevision::query()->count())->toBe(2);
    expect(HistorialCasoRevision::query()->where('caso_id', revCaso($b)->id)->orderBy('id')->pluck('evento')->all())
        ->toBe(['creado', 'resuelto_en_origen', 'reabierto']);

    // El historial es inmutable.
    expect(fn () => DB::table('historial_casos_revision')->where('caso_id', revCaso($b)->id)->delete())->toThrow(Exception::class);
});

it('el supervisor toma y resuelve delegando en la fuente; el reintento con la misma llave no repite la acción', function () {
    $uuid = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '300.00');
    revConciliar();
    $caso = revCaso($uuid);
    $h = encabezadosApi($this->supervisor, $this->empresa);

    $lista = $this->withHeaders($h)->getJson('/api/v1/revisiones/casos')->assertOk();
    expect(array_column($lista->json('data'), 'uuid'))->toBe([$caso->uuid])
        ->and($lista->json('data.0.monto'))->toBe('300.00')
        ->and($lista->json('data.0'))->not->toHaveKey('id');

    $detalle = $this->withHeaders($h)->getJson("/api/v1/revisiones/casos/{$caso->uuid}")->assertOk();
    expect(array_column($detalle->json('data.acciones'), 'clave'))->toBe(['atender', 'anotar']);

    $this->withHeaders($h)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/tomar")->assertOk()->assertJsonPath('data.estado', 'asignado')
        ->assertJsonPath('data.asignado_a_uuid', $this->supervisor->uuid);

    // Acción que no cierra: el caso sigue asignado.
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'anotar'])
        ->assertOk()->assertJsonPath('data.resuelto', false)->assertJsonPath('data.estado', 'asignado');

    // Datos inválidos para la acción: 422 sin efecto.
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'atender', 'datos' => ['nota' => 'x']])
        ->assertStatus(422);
    // Sin Idempotency-Key: 428.
    $this->flushHeaders()->withHeaders($h)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'atender', 'datos' => ['nota' => 'revisado']])->assertStatus(428);

    $llave = (string) Str::uuid7();
    $cuerpo = ['accion' => 'atender', 'datos' => ['nota' => 'Revisado con el gestor']];
    $this->withHeaders($h + ['Idempotency-Key' => $llave])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", $cuerpo)
        ->assertOk()->assertJsonPath('data.resuelto', true)->assertJsonPath('data.estado', 'resuelto')
        ->assertJsonPath('data.resultado.estado_fuente', 'atendido');
    $this->withHeaders($h + ['Idempotency-Key' => $llave])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", $cuerpo)
        ->assertOk()->assertJsonPath('data.resuelto', true);

    expect(FuentePruebaRevision::$registros[$uuid]['atenciones'])->toBe(2) // anotar + atender (el reintento no volvió a ejecutar)
        ->and(revCaso($uuid)->resuelto_por)->toBe($this->supervisor->id)
        ->and(revCaso($uuid)->accion_resolucion)->toBe('atender')
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'revisiones.caso.resolver')->count())->toBe(2);

    // Ya resuelto: no admite más acciones.
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", $cuerpo)
        ->assertStatus(409)->assertJsonPath('error.codigo', 'revisiones.caso_cerrado');
});

it('segregación: quien generó la operación no puede tomarla, recibirla, resolverla ni descartarla', function () {
    $uuid = revPendiente($this->empresa->id, $this->sucursal->id, $this->supervisor, '50.00');
    revConciliar();
    $caso = revCaso($uuid);
    $h = encabezadosApi($this->supervisor, $this->empresa);

    $this->withHeaders($h)->postJson("/api/v1/revisiones/casos/{$caso->uuid}/tomar")->assertStatus(403)->assertJsonPath('error.codigo', 'revisiones.segregacion');
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/resolver", ['accion' => 'atender', 'datos' => ['nota' => 'mío']])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'revisiones.segregacion');
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson("/api/v1/revisiones/casos/{$caso->uuid}/descartar", ['motivo' => 'Lo descarto yo mismo'])
        ->assertStatus(403);
    $this->withHeaders(encabezadosApi($this->mesa, $this->empresa))->postJson("/api/v1/revisiones/casos/{$caso->uuid}/asignar", ['usuario_uuid' => $this->supervisor->uuid])
        ->assertStatus(403)->assertJsonPath('error.codigo', 'revisiones.segregacion');

    expect(FuentePruebaRevision::$registros[$uuid]['atenciones'])->toBe(0)
        ->and(revCaso($uuid)->estado->value)->toBe('abierto');
});

it('permisos y visibilidad: propia, sucursal y todas; sin permiso 403; caso ajeno 404', function () {
    $mio = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '10.00');
    $otro = revPendiente($this->empresa->id, $this->otraSucursal->id, $this->gestor, '20.00');
    $sinSucursal = revPendiente($this->empresa->id, null, $this->gestor, '30.00');
    revConciliar();

    $ver = fn (User $u) => array_column($this->withHeaders(encabezadosApi($u, $this->empresa))->getJson('/api/v1/revisiones/casos')->assertOk()->json('data'), 'fuente_uuid');

    expect($ver($this->supervisor))->toBe([$mio])
        ->and($ver($this->ajeno))->toBe([$otro])
        ->and($ver($this->mesa))->toEqualCanonicalizing([$mio, $otro, $sinSucursal])
        ->and($ver($this->analista))->toBe([]);

    // Asignación a una persona con bandeja propia.
    $this->withHeaders(encabezadosApi($this->mesa, $this->empresa))->postJson('/api/v1/revisiones/casos/'.revCaso($mio)->uuid.'/asignar', ['usuario_uuid' => $this->analista->uuid])
        ->assertOk()->assertJsonPath('data.asignado_a_uuid', $this->analista->uuid);
    // No se asigna a quien no puede resolver en el ámbito del caso.
    $this->withHeaders(encabezadosApi($this->mesa, $this->empresa))->postJson('/api/v1/revisiones/casos/'.revCaso($otro)->uuid.'/asignar', ['usuario_uuid' => $this->analista->uuid])
        ->assertStatus(422)->assertJsonPath('error.codigo', 'revisiones.asignado_sin_permiso');
    expect($ver($this->analista))->toBe([$mio]);

    // Caso de otra sucursal: no existe para el supervisor.
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa))->getJson('/api/v1/revisiones/casos/'.revCaso($otro)->uuid)->assertNotFound();
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa) + ['Idempotency-Key' => (string) Str::uuid7()])->postJson('/api/v1/revisiones/casos/'.revCaso($otro)->uuid.'/resolver', ['accion' => 'atender', 'datos' => ['nota' => 'ajeno']])
        ->assertNotFound();

    // Sin ningún permiso de bandeja.
    $this->withHeaders(encabezadosApi($this->gestor, $this->empresa))->getJson('/api/v1/revisiones/casos')->assertForbidden();
    // Sin permiso de descartar / exportar / SLA / conciliar.
    $this->withHeaders(encabezadosApi($this->ajeno, $this->empresa) + ['Idempotency-Key' => (string) Str::uuid7()])
        ->postJson('/api/v1/revisiones/casos/'.revCaso($otro)->uuid.'/descartar', ['motivo' => 'No corresponde a la sucursal'])->assertForbidden();
    $this->withHeaders(encabezadosApi($this->ajeno, $this->empresa))->get('/api/v1/revisiones/exportar')->assertForbidden();
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa))->putJson('/api/v1/revisiones/tipos/prueba.pendiente/sla', ['horas_atencion' => 1])->assertForbidden();
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa))->postJson('/api/v1/revisiones/conciliar')->assertForbidden();

    // Descartar con motivo (no toca el origen); motivo corto rechazado.
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa) + ['Idempotency-Key' => (string) Str::uuid7()])->postJson('/api/v1/revisiones/casos/'.revCaso($mio)->uuid.'/descartar', ['motivo' => 'corto'])->assertStatus(422);
    $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa) + ['Idempotency-Key' => (string) Str::uuid7()])->postJson('/api/v1/revisiones/casos/'.revCaso($mio)->uuid.'/descartar', ['motivo' => 'Duplicado de otro caso ya atendido'])
        ->assertOk()->assertJsonPath('data.estado', 'descartado');
    expect(FuentePruebaRevision::$registros[$mio]['pendiente'])->toBeTrue();
    // Un descartado no se reabre en la conciliación aunque el origen siga pendiente.
    revConciliar();
    expect(revCaso($mio)->estado->value)->toBe('descartado');

    // Exportación CSV de lo visible.
    $csv = $this->withHeaders(encabezadosApi($this->supervisor, $this->empresa))->get('/api/v1/revisiones/exportar?estado=todos')->assertOk()->streamedContent();
    expect($csv)->toContain('fuente_uuid')->toContain($mio)->not->toContain($otro);
});

it('tenancy: los casos de una empresa no existen para otra', function () {
    $uuid = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '10.00');
    revConciliar();
    $caso = revCaso($uuid);

    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    $mesaOtra = usuarioConPermisos($otra, [P::BANDEJA_VER_TODAS, P::CASO_RESOLVER, P::METRICAS_VER]);
    expect(CasoRevision::query()->count())->toBe(0)
        ->and(app(IndiceCasosRevision::class)->conciliar(['prueba.pendiente'])['prueba.pendiente']['creado'])->toBe(0);

    $h = encabezadosApi($mesaOtra, $otra);
    expect($this->withHeaders($h)->getJson('/api/v1/revisiones/casos')->assertOk()->json('data'))->toBe([]);
    $this->withHeaders($h)->getJson("/api/v1/revisiones/casos/{$caso->uuid}")->assertNotFound();
    expect($this->withHeaders($h)->getJson('/api/v1/revisiones/metricas')->assertOk()->json('data.abiertos_por_tipo'))->toBe([]);

    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    expect(CasoRevision::query()->count())->toBe(1);
});

it('SLA configurable y escalamiento: supervisor al vencer, gerencia después; nunca duplica avisos', function () {
    $gerente = usuarioConPermisos($this->empresa, [P::ESCALAMIENTO_RECIBIR], $this->sucursal);
    $hMesa = encabezadosApi($this->mesa, $this->empresa);
    $this->withHeaders($hMesa)->putJson('/api/v1/revisiones/tipos/prueba.pendiente/sla', ['horas_atencion' => 1, 'horas_escalamiento' => 3])
        ->assertOk()->assertJsonPath('data.horas_atencion', 1)->assertJsonPath('data.configurada', true);
    expect(collect($this->withHeaders($hMesa)->getJson('/api/v1/revisiones/tipos')->assertOk()->json('data'))->firstWhere('tipo', 'prueba.pendiente')['horas_escalamiento'])->toBe(3);

    $uuid = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '500.00');
    revConciliar();
    $caso = revCaso($uuid);
    expect($caso->vence_en->toIso8601String())->toBe(Carbon::parse('2026-12-10 17:00:00')->toIso8601String());

    $avisos = fn (User $u) => DB::table('notificaciones')->where('usuario_id', $u->id)->where('origen', 'revisiones.escalamiento')->count();

    // Antes de vencer: nada.
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id])->assertSuccessful();
    expect($avisos($this->supervisor))->toBe(0);

    // Vencido (17:30): aviso al supervisor de la sucursal (nunca al gestor que lo generó).
    Carbon::setTestNow('2026-12-10 17:30:00');
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id])->assertSuccessful();
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id])->assertSuccessful();
    expect($avisos($this->supervisor))->toBe(1)
        ->and($avisos($this->gestor))->toBe(0)
        ->and($avisos($gerente))->toBe(0)
        ->and(revCaso($uuid)->nivel_escalamiento)->toBe(1);

    // Sigue sin atender 3 h después del vencimiento (20:00): escala a gerencia.
    Carbon::setTestNow('2026-12-10 20:00:00');
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id])->assertSuccessful();
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id])->assertSuccessful();
    expect($avisos($gerente))->toBe(1)
        ->and(revCaso($uuid)->nivel_escalamiento)->toBe(2)
        ->and(HistorialCasoRevision::query()->where('caso_id', $caso->id)->where('evento', 'escalado')->count())->toBe(2);

    // Resumen diario al supervisor (una vez por día).
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id, '--resumen' => true])->assertSuccessful();
    $this->artisan('corelana:revisiones:escalar', ['--empresa' => $this->empresa->id, '--resumen' => true])->assertSuccessful();
    expect(DB::table('notificaciones')->where('usuario_id', $this->supervisor->id)->where('origen', 'revisiones.resumen_diario')->count())->toBe(1);
});

it('métricas: abiertos por tipo, antigüedad y tiempo medio de resolución por persona', function () {
    $a = revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '100.00', 5); // 11:00
    revPendiente($this->empresa->id, $this->sucursal->id, $this->gestor, '40.00', 30);      // hace 30 h
    revConciliar();
    $h = encabezadosApi($this->supervisor, $this->empresa);
    $this->withHeaders($h + ['Idempotency-Key' => (string) Str::uuid7()])->postJson('/api/v1/revisiones/casos/'.revCaso($a)->uuid.'/resolver', ['accion' => 'atender', 'datos' => ['nota' => 'listo']])->assertOk();

    $m = $this->withHeaders($h)->getJson('/api/v1/revisiones/metricas?desde=2026-12-10&hasta=2026-12-10')->assertOk()->json('data');
    expect($m['abiertos_por_tipo'])->toBe([['tipo' => 'prueba.pendiente', 'abiertos' => 1, 'vencidos' => 1, 'asignados' => 0, 'monto' => '40.00']])
        ->and($m['antiguedad'])->toMatchArray(['menos_4h' => 0, 'de_4_a_24h' => 0, 'de_1_a_3d' => 1, 'mas_3d' => 0, 'horas_mas_antiguo' => 30])
        // Resuelto a las 16:00 un pendiente de las 11:00: 300 minutos, fuera del SLA de 2 h.
        ->and($m['resolucion_por_persona'])->toBe([['usuario_uuid' => $this->supervisor->uuid, 'resueltos' => 1, 'minutos_promedio_resolucion' => 300, 'fuera_de_sla' => 1]]);

    $this->withHeaders(encabezadosApi($this->analista, $this->empresa))->getJson('/api/v1/revisiones/metricas')->assertForbidden();
});
