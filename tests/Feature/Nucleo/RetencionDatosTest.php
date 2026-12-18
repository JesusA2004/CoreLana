<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use App\Nucleo\Retencion\EjecutorRetencion;
use App\Nucleo\Retencion\GuardiaInmutabilidad;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Notificación (y su envío push) creada hace $dias días. */
function notificacionDeHace(int $empresaId, int $usuarioId, int $dias, bool $leida, string $estadoEnvio = 'enviado'): int
{
    $fecha = now()->subDays($dias);
    $id = DB::table('notificaciones')->insertGetId([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $empresaId, 'usuario_id' => $usuarioId,
        'categoria' => 'sistema', 'titulo' => 'Aviso', 'cuerpo' => 'Texto', 'visible_en_bandeja' => true,
        'leida_en' => $leida ? $fecha : null, 'clave_idempotencia' => (string) Str::uuid7(),
        'fecha_local' => $fecha->toDateString(), 'created_at' => $fecha, 'updated_at' => $fecha,
    ]);
    DB::table('envios_notificacion')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $empresaId, 'notificacion_id' => $id, 'canal' => 'push',
        'proveedor' => 'simulador', 'estado' => $estadoEnvio, 'cuerpo' => 'Texto', 'clave_idempotencia' => (string) Str::uuid7(),
        'created_at' => $fecha, 'updated_at' => $fecha,
    ]);

    return $id;
}

beforeEach(function () {
    config()->set('retencion.pausa_ms', 0);
    $this->empresa = Empresa::factory()->create();
    $this->usuario = User::factory()->create();
});

it('la simulación (por defecto) no borra nada y deja registro por política', function () {
    notificacionDeHace($this->empresa->id, $this->usuario->id, 70, true);

    $this->artisan('corelana:retencion:ejecutar', ['--tabla' => 'notificaciones'])->assertSuccessful();

    expect(DB::table('notificaciones')->count())->toBe(1);
    $registro = DB::table('registros_retencion')->where('politica', 'notificaciones_leidas')->first();
    expect($registro->modo)->toBe('simulacion')
        ->and((int) $registro->filas_candidatas)->toBe(1)
        ->and((int) $registro->filas_eliminadas)->toBe(0)
        ->and(DB::table('registros_retencion')->where('politica', 'notificaciones_no_leidas')->count())->toBe(1);
});

it('purga notificaciones leídas >60 días y no leídas >90 días; conserva las recientes', function () {
    $leidaVieja = notificacionDeHace($this->empresa->id, $this->usuario->id, 61, true);
    $leidaReciente = notificacionDeHace($this->empresa->id, $this->usuario->id, 59, true);
    $noLeida70 = notificacionDeHace($this->empresa->id, $this->usuario->id, 70, false);
    $noLeida95 = notificacionDeHace($this->empresa->id, $this->usuario->id, 95, false);

    $this->artisan('corelana:retencion:ejecutar', ['--tabla' => 'notificaciones', '--ejecutar' => true])->assertSuccessful();

    expect(DB::table('notificaciones')->orderBy('id')->pluck('id')->all())->toBe([$leidaReciente, $noLeida70])
        ->and(DB::table('envios_notificacion')->whereIn('notificacion_id', [$leidaVieja, $noLeida95])->count())->toBe(0); // cascada

    $leidas = DB::table('registros_retencion')->where('politica', 'notificaciones_leidas')->first();
    expect($leidas->modo)->toBe('ejecucion')->and($leidas->resultado)->toBe('exito')
        ->and((int) $leidas->filas_eliminadas)->toBe(1)
        ->and($leidas->desde)->not->toBeNull()->and($leidas->hasta)->not->toBeNull();
    expect((int) DB::table('registros_retencion')->where('politica', 'notificaciones_no_leidas')->value('filas_eliminadas'))->toBe(1);
});

it('borra por lotes pequeños hasta agotar las candidatas', function () {
    config()->set('retencion.lote', 2);
    foreach (range(1, 5) as $i) {
        notificacionDeHace($this->empresa->id, $this->usuario->id, 100 + $i, true);
    }
    notificacionDeHace($this->empresa->id, $this->usuario->id, 1, true);

    $r = app(EjecutorRetencion::class)->ejecutarTodas('notificaciones_leidas', true)[0];

    expect($r->eliminadas)->toBe(5)->and($r->lotes)->toBe(3)->and($r->resultado)->toBe('exito')
        ->and(DB::table('notificaciones')->count())->toBe(1);
});

it('respeta el tope de lotes y marca la corrida como parcial', function () {
    config()->set('retencion.lote', 1);
    config()->set('retencion.max_lotes', 2);
    foreach (range(1, 3) as $i) {
        notificacionDeHace($this->empresa->id, $this->usuario->id, 100 + $i, true);
    }

    $r = app(EjecutorRetencion::class)->ejecutarTodas('notificaciones_leidas', true)[0];

    expect($r->eliminadas)->toBe(2)->and($r->resultado)->toBe('parcial')->and(DB::table('notificaciones')->count())->toBe(1);
});

it('nunca borra envíos pendientes ni eventos del outbox sin publicar', function () {
    $n = notificacionDeHace($this->empresa->id, $this->usuario->id, 10, false, 'pendiente');
    DB::table('envios_notificacion')->where('notificacion_id', $n)->update(['created_at' => now()->subDays(200)]);
    foreach ([null, now()->subDays(40)] as $publicado) {
        DB::table('eventos_outbox')->insert([
            'uuid' => (string) Str::uuid7(), 'tipo' => 'prueba.evento', 'agregado_tipo' => 'x', 'agregado_id' => 1,
            'carga' => '{}', 'ocurrido_en' => now()->subDays(60), 'publicado_en' => $publicado,
        ]);
    }

    app(EjecutorRetencion::class)->ejecutarTodas('envios_notificacion', true);
    app(EjecutorRetencion::class)->ejecutarTodas('eventos_outbox', true);

    expect(DB::table('envios_notificacion')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->value('publicado_en'))->toBeNull();
});

it('depura tablas de infraestructura con fechas epoch (caché, sesiones)', function () {
    DB::table('cache')->insert([
        ['key' => 'vencida', 'value' => 'x', 'expiration' => now()->subMinute()->getTimestamp()],
        ['key' => 'vigente', 'value' => 'x', 'expiration' => now()->addHour()->getTimestamp()],
    ]);
    DB::table('sessions')->insert([
        ['id' => 'vieja', 'payload' => 'x', 'last_activity' => now()->subDays(3)->getTimestamp()],
        ['id' => 'activa', 'payload' => 'x', 'last_activity' => now()->getTimestamp()],
    ]);

    app(EjecutorRetencion::class)->ejecutarTodas('cache', true);
    app(EjecutorRetencion::class)->ejecutarTodas('sessions', true);

    expect(DB::table('cache')->pluck('key')->all())->toBe(['vigente'])
        ->and(DB::table('sessions')->pluck('id')->all())->toBe(['activa']);
});

it('rechaza políticas sobre tablas inmutables, particionadas o prohibidas y lo registra', function () {
    config()->set('retencion.politicas', [
        'inmutable' => ['tabla' => 'consultas_buro', 'columna' => 'created_at', 'dias' => 1],
        'bitacora' => ['tabla' => 'bitacoras_auditoria', 'columna' => 'creado_en', 'dias' => 1],
        'particion_bitacora' => ['tabla' => 'bitacoras_auditoria_default', 'columna' => 'creado_en', 'dias' => 1],
        'creditos' => ['tabla' => 'creditos', 'columna' => 'created_at', 'dias' => 1],
        'inexistente' => ['tabla' => 'no_existe_tabla', 'columna' => 'created_at', 'dias' => 1],
    ]);
    // Tabla sin trigger pero en la lista negra.
    config()->set('retencion.tablas_prohibidas', ['zonas']);
    config()->set('retencion.politicas.lista_negra', ['tabla' => 'zonas', 'columna' => 'created_at', 'dias' => 1]);

    $resultados = app(EjecutorRetencion::class)->ejecutarTodas(null, true);

    expect(collect($resultados)->pluck('resultado')->unique()->all())->toBe(['rechazada'])
        ->and(DB::table('registros_retencion')->where('resultado', 'rechazada')->count())->toBe(6)
        ->and(app(GuardiaInmutabilidad::class)->tieneTriggerInmutable('bitacoras_auditoria_default'))->toBeTrue()
        ->and(app(GuardiaInmutabilidad::class)->tieneTriggerInmutable('notificaciones'))->toBeFalse();

    $this->artisan('corelana:retencion:ejecutar', ['--tabla' => 'creditos', '--ejecutar' => true])->assertFailed();
});

it('registros_retencion es inmutable', function () {
    app(EjecutorRetencion::class)->ejecutarTodas('cache', false);

    expect(fn () => DB::table('registros_retencion')->update(['filas_eliminadas' => 99]))->toThrow(QueryException::class);
});

it('la API de retención es solo para superadministrador con permiso', function () {
    $sa = User::factory()->create();
    DB::table('users')->where('id', $sa->id)->update(['es_superadministrador' => true]);
    $sa->refresh();
    $admin = usuarioConPermisos($this->empresa, ['plataforma.retencion.ver', 'plataforma.retencion.simular']);
    notificacionDeHace($this->empresa->id, $this->usuario->id, 70, true);

    $this->withHeaders(encabezadosApi($admin, $this->empresa))->getJson('/api/v1/auditoria/retencion/registros')->assertForbidden();

    olvidarAutenticacion();
    $h = encabezadosApi($sa, $this->empresa);
    $sim = $this->withHeaders($h)->postJson('/api/v1/auditoria/retencion/simular', ['tabla' => 'notificaciones'])->assertOk();
    expect($sim->json('data.politicas.0.filas_candidatas'))->toBe(1)
        ->and(DB::table('notificaciones')->count())->toBe(1);

    olvidarAutenticacion();
    $lista = $this->withHeaders($h)->getJson('/api/v1/auditoria/retencion/registros?tabla=notificaciones')->assertOk();
    expect($lista->json('data'))->toHaveCount(2)
        ->and($lista->json('data.0.ejecutado_por'))->toBe($sa->uuid)
        ->and($lista->json('data.0'))->not->toHaveKey('id');

    olvidarAutenticacion();
    $this->withHeaders($h)->getJson('/api/v1/auditoria/retencion/politicas')->assertOk()
        ->assertJsonPath('data.particionadas.1.tabla', 'puntos_rastreo');
});

it('purga las claves de idempotencia vencidas y conserva las vigentes (sustituye a corelana:idempotencia:purgar)', function () {
    $clave = fn (string $c, string $expira) => DB::table('claves_idempotencia')->insertGetId([
        'empresa_id' => $this->empresa->id, 'alcance' => 'pagos.aplicar', 'clave' => $c, 'hash_solicitud' => str_repeat('a', 64),
        'estado' => 'completada', 'respuesta' => '{}', 'expira_en' => $expira, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $vencida = $clave('vencida', now()->subMinute()->toIso8601String());
    $vigente = $clave('vigente', now()->addHours(72)->toIso8601String());

    $this->artisan('corelana:retencion:ejecutar', ['--tabla' => 'claves_idempotencia', '--ejecutar' => true])->assertSuccessful();

    expect(DB::table('claves_idempotencia')->pluck('id')->all())->toBe([$vigente])
        ->and(DB::table('claves_idempotencia')->where('id', $vencida)->exists())->toBeFalse()
        ->and((int) DB::table('registros_retencion')->where('politica', 'claves_idempotencia')->value('filas_eliminadas'))->toBe(1)
        ->and(array_key_exists('corelana:idempotencia:purgar', Artisan::all()))->toBeFalse();
});
