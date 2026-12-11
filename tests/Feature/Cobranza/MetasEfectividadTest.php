<?php

use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Cobranza\Servicios\CalculadoraEfectividad;
use App\Dominios\Cobranza\Servicios\ServicioMetas;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Conjunto armado a mano (periodo P02 = 2026-02-01..2026-02-28; cuota 1 de cada crédito vence 2026-02-15,
 * 888.49 = 100.00 interés + 788.49 capital):
 *   C1: titular A, ruta R1; paga 888.49 el 02-15 (operó A)            → sano 888.49
 *   C2: titular A, ruta R1; paga 400.00 el 02-20 (operó el volante V)  → moratorio 788.49×18%×5/360 = 1.97
 *       (no cuenta), interés 100.00 + capital 298.03 = 398.03 en ATRASO (02-20 > 02-15, contrato vence 2027)
 *   C3: titular B, ruta R2; paga 888.49 el 02-14 (operó B)            → sano 888.49
 * Metas (foto al abrir): A = 1776.98, B = 888.49, R1 = 1776.98, R2 = 888.49, sucursal = 2665.47.
 * Efectividad:
 *   A  = 888.49 / 1776.98                    = 0.500000000000
 *   B  = 888.49 / 888.49                     = 1.000000000000
 *   V  = sin meta (porcentaje nulo), cobrado atraso 398.03
 *   R1 = (888.49 + 398.03) / 1776.98 = 1286.52 / 1776.98 = 0.723992391586 ; atraso 398.03/1776.98 = 0.223992391586 ; mora 490.46
 *   Sucursal = 2175.01 / 2665.47 = 0.815994927724 ; sano 1776.98/2665.47 = 0.666666666667 ; mora 490.46
 */

beforeEach(function () {
    $this->c = cobEscenario($this);
    $c = $this->c;
    $this->c1 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $this->c2 = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $this->c3 = cobCredito($c, $c['gestor_b'], $c['ruta_2']);
});

/** @param  list<array<string, mixed>>  $filas */
function cobFila(array $filas, string $tipo, int $id): array
{
    foreach ($filas as $f) {
        if ($f['alcance_tipo'] === $tipo && $f['alcance_id'] === $id) {
            return $f;
        }
    }

    throw new RuntimeException("Sin fila {$tipo}:{$id}");
}

it('fotografía la meta al abrir y calcula efectividad por gestor, ruta y sucursal', function () {
    $c = $this->c;
    cobHoy('2026-02-01');
    $p = app(ServicioMetas::class)->abrir($c['usuario'], 'P02', 'Febrero 2026', '2026-02-01', '2026-02-28');

    $metas = DB::table('metas_cobranza')->where('periodo_id', $p->id)->orderBy('alcance_tipo')->orderBy('alcance_id')
        ->get()->map(fn ($m) => [$m->alcance_tipo, (int) $m->alcance_id, (string) $m->monto_meta, (int) $m->contratos])->all();
    expect($metas)->toBe([
        ['gestor', $c['gestor_a']->id, '1776.98', 2],
        ['gestor', $c['gestor_b']->id, '888.49', 1],
        ['ruta', $c['ruta_1']->id, '1776.98', 2],
        ['ruta', $c['ruta_2']->id, '888.49', 1],
        ['sucursal', $c['sucursal']->id, '2665.47', 3],
    ]);

    cobHoy('2026-02-14');
    cobPagar($this->c3, '888.49', '2026-02-14', $c['gestor_b']);
    cobHoy('2026-02-15');
    cobPagar($this->c1, '888.49', '2026-02-15', $c['gestor_a']);
    cobHoy('2026-02-20');
    cobPagar($this->c2, '400.00', '2026-02-20', $c['volante']);

    $filas = app(CalculadoraEfectividad::class)->calcular($p->fresh());
    $a = cobFila($filas, 'gestor', $c['gestor_a']->id);
    expect([$a['monto_meta'], $a['cobrado_sano'], $a['cobrado_atraso'], $a['porcentaje_efectividad'], $a['mora']])
        ->toBe(['1776.98', '888.49', '0.00', '0.500000000000', '888.49']);
    $b = cobFila($filas, 'gestor', $c['gestor_b']->id);
    expect([$b['cobrado_sano'], $b['porcentaje_efectividad'], $b['contratos_cobrados']])->toBe(['888.49', '1.000000000000', 1]);
    $v = cobFila($filas, 'gestor', $c['volante']->id);
    expect([$v['monto_meta'], $v['cobrado_atraso'], $v['porcentaje_efectividad']])->toBe(['0.00', '398.03', null]);
    $r1 = cobFila($filas, 'ruta', $c['ruta_1']->id);
    expect([$r1['cobrado_sano'], $r1['cobrado_atraso'], $r1['cobrado_total'], $r1['porcentaje_atraso'], $r1['porcentaje_efectividad'], $r1['mora'], $r1['contratos_cobrados']])
        ->toBe(['888.49', '398.03', '1286.52', '0.223992391586', '0.723992391586', '490.46', 2]);
    $s = cobFila($filas, 'sucursal', $c['sucursal']->id);
    expect([$s['cobrado_total'], $s['porcentaje_sano'], $s['porcentaje_efectividad'], $s['mora']])
        ->toBe(['2175.01', '0.666666666667', '0.815994927724', '490.46']);

    // API: equipo (por ruta) y propia del gestor.
    Sanctum::actingAs($c['gestor_a']);
    $this->getJson("/api/v1/cobranza/periodos/{$p->uuid}/mi-efectividad")->assertOk()
        ->assertJsonPath('data.alcance_uuid', $c['gestor_a']->uuid)
        ->assertJsonPath('data.porcentaje_efectividad', '0.500000000000');
    $this->getJson("/api/v1/cobranza/periodos/{$p->uuid}/efectividad?alcance=ruta")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.alcance_uuid', $c['ruta_1']->uuid)
        ->assertJsonPath('data.0.cobrado_total', '1286.52');
});

it('el cierre es una foto inmutable y el pago extemporáneo cuenta en el siguiente periodo abierto', function () {
    $c = $this->c;
    cobHoy('2026-02-01');
    $metas = app(ServicioMetas::class);
    $p1 = $metas->abrir($c['usuario'], 'P02', 'Febrero 2026', '2026-02-01', '2026-02-28');
    cobHoy('2026-02-15');
    cobPagar($this->c1, '888.49', '2026-02-15', $c['gestor_a']);

    cobHoy('2026-03-01', '15:00:00');
    $p2 = $metas->abrir($c['usuario'], 'P03', 'Marzo 2026', '2026-03-01', '2026-03-31');
    $p1 = $metas->cerrar($p1, $c['usuario']);
    $antes = $metas->efectividad($p1->fresh(), AlcanceMeta::Ruta);

    // Pago con fecha valor 2026-02-25 registrado DESPUÉS del cierre de P02 (ADR 0005).
    // C2: moratorio 788.49×18%×10/360 = 3.94 (no cuenta); 300.00 − 3.94 = 296.06 en atraso (100.00 interés + 196.06 capital).
    cobHoy('2026-03-02');
    cobPagar($this->c2, '300.00', '2026-02-25', $c['gestor_a']);

    expect($metas->efectividad($p1->fresh(), AlcanceMeta::Ruta))->toBe($antes);
    expect(cobFila($antes, 'ruta', $c['ruta_1']->id)['cobrado_total'])->toBe('888.49')
        ->and(cobFila(app(CalculadoraEfectividad::class)->calcular($p1->fresh(), AlcanceMeta::Ruta), 'ruta', $c['ruta_1']->id)['cobrado_total'])->toBe('888.49');

    // Meta de P03: cuota 2 (03-15) de los 3 créditos = 3 × 888.49 = 2665.47; C2 sigue debiendo la cuota 1
    // (fuera del rango de P03) y su pago extemporáneo cuenta como cobro de atraso en P03.
    $r1p2 = cobFila(app(CalculadoraEfectividad::class)->calcular($p2->fresh(), AlcanceMeta::Ruta), 'ruta', $c['ruta_1']->id);
    expect([$r1p2['monto_meta'], $r1p2['cobrado_atraso'], $r1p2['cobrado_sano']])->toBe(['1776.98', '296.06', '0.00']);

    // Inmutabilidad en base de datos.
    expect(fn () => DB::transaction(fn () => DB::table('resultados_efectividad')->where('periodo_id', $p1->id)->update(['cobrado_total' => '0'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('metas_cobranza')->where('periodo_id', $p1->id)->delete()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('periodos_cobranza')->where('id', $p1->id)->update(['nombre' => 'otro'])))->toThrow(QueryException::class);
    Sanctum::actingAs($c['usuario']);
    $this->postJson("/api/v1/cobranza/periodos/{$p1->uuid}/cerrar")->assertStatus(409);
    // Periodo traslapado.
    $this->postJson('/api/v1/cobranza/periodos', ['clave' => 'X', 'nombre' => 'x', 'desde' => '2026-03-10', 'hasta' => '2026-04-10'])->assertStatus(409);
    expect(PeriodoCobranza::query()->count())->toBe(2);
});
