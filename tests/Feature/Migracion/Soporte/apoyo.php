<?php

/*
| Apoyo de las pruebas de Migración (require_once). Datos 100 % SINTÉTICOS (fixtures/*.csv, nombres
| ficticios). Corte 2026-01-10. Valores esperados calculados a mano en docs/migracion.md §8.
*/

use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

require_once __DIR__.'/../../Pagos/Soporte/apoyo.php';

function fixtureMigracion(string $nombre): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nombre, (string) file_get_contents(__DIR__.'/../fixtures/'.$nombre));
}

/**
 * Contexto de Pagos (catálogo contable, caja, medios) + gestor y mapeos de la cartera sintética:
 * PROD-PRUEBA → versión publicada, PROM01 → usuario base, GEST01 → gestor. La sucursal ORI se
 * resuelve sola por prefijo de contrato y MENSUAL/CATORCENAL, VIGENTE/VENCIDO por los defaults.
 *
 * @return array<string, mixed>
 */
function prepararMigracion(TestCase $prueba, array $denegados = []): array
{
    $c = prepararPagos($prueba, $denegados);
    $c['gestor'] = otroUsuarioPagos($c);
    $c['autorizador_lote'] = otroUsuarioPagos($c);
    Sanctum::actingAs($c['usuario']);
    $prueba->putJson('/api/v1/migracion/mapeos', ['mapeos' => [
        ['tipo' => 'producto', 'valor_origen' => 'prod-prueba', 'destino_uuid' => $c['version']->uuid],
        ['tipo' => 'usuario', 'valor_origen' => 'PROM01', 'destino_uuid' => $c['usuario']->uuid],
        ['tipo' => 'usuario', 'valor_origen' => 'GEST01', 'destino_uuid' => $c['gestor']->uuid],
    ]])->assertOk()->assertJsonPath('data.guardados', 3);

    return $c;
}

/** Carga la cartera sintética (saldos + calendario) al corte 2026-01-10. */
function cargarCartera(TestCase $prueba, string $saldos = 'cartera_saldos.csv', string $calendario = 'cartera_calendario.csv'): LoteMigracion
{
    $r = $prueba->post('/api/v1/migracion/lotes', [
        'tipo_fuente' => 'cartera',
        'fecha_corte' => '2026-01-10',
        'archivos' => ['saldos' => fixtureMigracion($saldos), 'calendario' => fixtureMigracion($calendario)],
    ], ['Accept' => 'application/json']);
    $r->assertCreated();

    return LoteMigracion::query()->where('uuid', $r->json('data.uuid'))->sole();
}

/** Carga, valida, simula (omitiendo filas con error), autoriza (otra persona) y aplica. */
function migrarCartera(TestCase $prueba, array $c): LoteMigracion
{
    $lote = cargarCartera($prueba);
    $prueba->postJson("/api/v1/migracion/lotes/{$lote->uuid}/validar")->assertStatus(202);
    $prueba->postJson("/api/v1/migracion/lotes/{$lote->uuid}/simular", ['omitir_errores' => true])->assertStatus(202)->assertJsonPath('data.estado', 'simulado');
    Sanctum::actingAs($c['autorizador_lote']);
    $prueba->postJson("/api/v1/migracion/lotes/{$lote->uuid}/autorizar")->assertOk()->assertJsonPath('data.estado', 'autorizado');
    Sanctum::actingAs($c['usuario']);
    $prueba->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(202)->assertJsonPath('data.estado', 'aplicado');

    return $lote->fresh() ?? $lote;
}

/** @return array<string, string> categoria => saldo (cadena) de las cuotas no pagadas del crédito */
function saldosMigrados(int $creditoId): array
{
    $r = [];
    foreach (DB::select(
        'SELECT cc.categoria, SUM(cc.saldo) AS s FROM conceptos_cuota cc JOIN cuotas cu ON cu.id = cc.cuota_id
          WHERE cu.credito_id = ? AND cu.vigente GROUP BY cc.categoria ORDER BY cc.categoria',
        [$creditoId]
    ) as $f) {
        if ((string) $f->s !== '0.00') {
            $r[$f->categoria] = (string) $f->s;
        }
    }

    return $r;
}

function usuarioMigracion(array $c): User
{
    return $c['usuario'];
}
