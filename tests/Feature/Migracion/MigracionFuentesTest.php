<?php

use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Modelos\MapeoMigracion;
use App\Dominios\Migracion\Permisos;
use App\Dominios\Personas\Enums\EstadoColaborador;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

require_once __DIR__.'/Soporte/apoyo.php';

/** Carga + valida + simula (omitiendo errores) + autoriza + aplica un lote de una sola fuente. */
function migrarFuente(TestCase $prueba, User $operador, User $autorizador, string $tipo, string $archivo, array $extra = []): LoteMigracion
{
    Sanctum::actingAs($operador);
    $r = $prueba->post('/api/v1/migracion/lotes', ['tipo_fuente' => $tipo, 'archivos' => [$tipo => fixtureMigracion($archivo)]] + $extra, ['Accept' => 'application/json'])->assertCreated();
    $uuid = $r->json('data.uuid');
    $prueba->postJson("/api/v1/migracion/lotes/{$uuid}/validar")->assertStatus(202);
    $prueba->postJson("/api/v1/migracion/lotes/{$uuid}/simular", ['omitir_errores' => true])->assertStatus(202)->assertJsonPath('data.estado', 'simulado');
    Sanctum::actingAs($autorizador);
    $prueba->postJson("/api/v1/migracion/lotes/{$uuid}/autorizar")->assertOk();
    Sanctum::actingAs($operador);
    $prueba->postJson("/api/v1/migracion/lotes/{$uuid}/aplicar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(202)->assertJsonPath('data.estado', 'aplicado');

    return LoteMigracion::query()->where('uuid', $uuid)->sole();
}

it('empleados: colaboradores con número de empleado, usuario opcional, bajas y mapeo automático del código', function () {
    $c = prepararPagos($this);
    $lote = migrarFuente($this, $c['usuario'], otroUsuarioPagos($c), 'empleados', 'empleados.csv', ['crear_usuarios' => true]);

    expect(FilaMigracion::query()->where('lote_id', $lote->id)->where('estado', 'omitida')->count())->toBe(1) // fila sin código, omitida
        ->and(Colaborador::query()->count())->toBe(3);
    $prom = Colaborador::query()->where('numero_empleado', 'PROM01')->sole();
    $usuario = User::query()->whereKey($prom->usuario_id)->sole();
    expect($usuario->email)->toBe('eva.muestra@ejemplo.test')
        ->and($prom->sucursal_id)->toBe($c['sucursal']->id)
        ->and(MapeoMigracion::query()->where('tipo', TipoMapeo::Usuario->value)->where('valor_origen', 'PROM01')->value('destino_id'))->toBe($usuario->id)
        ->and(Colaborador::query()->where('numero_empleado', 'GEST01')->value('usuario_id'))->toBeNull()
        ->and(Colaborador::query()->where('numero_empleado', 'BAJA01')->sole()->estado)->toBe(EstadoColaborador::Baja);

    // Reversión: da de baja a los colaboradores creados y quita los mapeos automáticos.
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/revertir", ['motivo' => 'Archivo de empleados incorrecto'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(202)->assertJsonPath('data.estado', 'revertido');
    expect(Colaborador::query()->where('estado', '<>', EstadoColaborador::Baja->value)->count())->toBe(0)
        ->and(MapeoMigracion::query()->where('tipo', TipoMapeo::Usuario->value)->where('automatico', true)->count())->toBe(0);
});

it('cobranza histórica: solo referencia, ligada al crédito migrado, sin tocar saldos', function () {
    $c = prepararMigracion($this);
    migrarCartera($this, $c);
    $saldo = DB::table('saldos_credito')->sum('saldo_total');

    $lote = migrarFuente($this, $c['usuario'], $c['autorizador_lote'], 'cobranza', 'cobranza.csv');
    expect(FilaMigracion::query()->where('lote_id', $lote->id)->where('estado', 'omitida')->value('clave'))->toBe('ORI25M0007') // total 11.00 ≠ componentes 10.00
        ->and(DB::table('pagos_historicos_migracion')->count())->toBe(3)
        ->and(DB::table('pagos_historicos_migracion')->whereNull('credito_id')->count())->toBe(0)
        ->and((string) DB::table('pagos_historicos_migracion')->sum('total'))->toBe('2072.50') // 520.00 + 780.00 + 772.50
        ->and($lote->resumen['aplicacion']['total'])->toBe('2072.50')
        ->and(DB::table('pagos')->count())->toBe(0)
        ->and((string) DB::table('saldos_credito')->sum('saldo_total'))->toBe((string) $saldo);

    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/revertir", ['motivo' => 'Recargar la cobranza'], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(202);
    expect(DB::table('pagos_historicos_migracion')->count())->toBe(0);
});

it('cada acción exige su permiso', function () {
    $c = prepararMigracion($this, [Permisos::LOTE_APLICAR, Permisos::CONCILIACION_EXPORTAR, Permisos::LOTE_REVERTIR]);
    $lote = cargarCartera($this);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/validar")->assertStatus(202);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/simular", ['omitir_errores' => true])->assertStatus(202);
    Sanctum::actingAs($c['autorizador_lote']);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/autorizar")->assertOk();
    Sanctum::actingAs($c['usuario']);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();
    $this->get("/api/v1/migracion/lotes/{$lote->uuid}/conciliacion/exportar", ['Accept' => 'application/json'])->assertForbidden();
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/revertir", ['motivo' => 'Sin permiso'], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();

    $verificados = collect($c['autorizador']->verificados)->pluck(0)->unique()->values()->all();
    expect($verificados)->toContain(Permisos::MAPEO_CONFIGURAR, Permisos::LOTE_CARGAR, Permisos::LOTE_VALIDAR, Permisos::LOTE_SIMULAR, Permisos::LOTE_AUTORIZAR);

    // El catálogo se sincroniza a spatie y la autorización del lote es dual.
    sincronizarPermisos();
    expect(Permission::query()->where('name', 'like', 'migracion.%')->count())->toBe(count(Permisos::definiciones()))
        ->and(Permisos::definiciones()[Permisos::LOTE_AUTORIZAR]['dual'] ?? false)->toBeTrue();
});

it('plantillas canónicas y mapeos inválidos', function () {
    prepararMigracion($this);
    $p = $this->getJson('/api/v1/migracion/plantillas')->assertOk()->json('data');
    $cartera = collect($p)->firstWhere('tipo_fuente', 'cartera');
    expect(collect($cartera['archivos'])->pluck('archivo')->all())->toBe(['saldos', 'calendario'])
        ->and(collect($cartera['archivos'][0]['columnas'])->pluck('columna')->all())->toContain('contrato', 'saldo_capital', 'saldo_interes');

    $this->putJson('/api/v1/migracion/mapeos', ['mapeos' => [['tipo' => 'sucursal', 'valor_origen' => 'X', 'destino_uuid' => (string) Str::uuid()]]])
        ->assertStatus(422)->assertJsonPath('error.codigo', 'migracion.mapeo_invalido');
    $this->putJson('/api/v1/migracion/mapeos', ['mapeos' => [['tipo' => 'estatus', 'valor_origen' => 'CASTIGADO', 'destino_valor' => 'excluir']]])->assertOk();
    expect(collect($this->getJson('/api/v1/migracion/mapeos?tipo=estatus')->json('data'))->pluck('destino')->all())->toBe(['excluir']);
});
