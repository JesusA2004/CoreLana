<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Conciliación al centavo de un lote de cartera: saldo del archivo de origen (Analítico de saldos)
 * contra el saldo de CoreLana AL CORTE, por crédito y concepto, más totales del lote.
 *
 * Saldo CoreLana al corte = Σ renglones del libro del crédito con fecha valor ≤ corte (cargo y ajuste
 * suman; pago y condonación restan): no depende de la fotografía de saldos ni de operaciones con fecha
 * valor posterior al corte (los pagos de después del arranque no descuadran la migración).
 */
final class ConciliadorMigracion
{
    /**
     * Renglones de conciliación (sin persistir).
     *
     * @return list<array{credito_id: int|null, numero_contrato: string|null, concepto: string, saldo_origen: string, saldo_corelana: string}>
     */
    public function calcular(LoteMigracion $lote, bool $conCreditoId = true): array
    {
        $corte = $lote->fecha_corte?->toDateString() ?? Carbon::today()->toDateString();
        $renglones = [];
        /** @var array<string, BigDecimal> $totOrigen */
        $totOrigen = [];
        /** @var array<string, BigDecimal> $totCore */
        $totCore = [];
        $cero = Decimal::monto(0);
        $filas = FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'credito')
            ->where('estado', EstadoFila::Aplicada->value)->whereNotNull('entidad_id')->orderBy('id')->lazyById(500);
        foreach ($filas as $fila) {
            $creditoId = (int) $fila->entidad_id;
            /** @var array<string, string> $origen */
            $origen = (array) ($fila->normalizado['saldos'] ?? []);
            $core = [];
            foreach (DB::select(
                "SELECT d.categoria, SUM(CASE WHEN d.efecto IN ('cargo','ajuste') THEN d.monto ELSE -d.monto END) AS saldo
                   FROM detalles_movimiento_credito d JOIN movimientos_credito m ON m.id = d.movimiento_id
                  WHERE d.credito_id = ? AND d.efecto <> 'saldo_a_favor' AND m.fecha_valor <= ?::date
                  GROUP BY d.categoria",
                [$creditoId, $corte]
            ) as $r) {
                $core[(string) $r->categoria] = Decimal::monto((string) $r->saldo);
            }
            $contrato = (string) ($fila->normalizado['contrato'] ?? $fila->clave);
            $sumaO = $sumaC = $cero;
            foreach (array_unique([...array_keys($origen), ...array_keys($core)]) as $concepto) {
                $o = Decimal::monto($origen[$concepto] ?? '0');
                $c = $core[$concepto] ?? $cero;
                if ($o->isZero() && $c->isZero()) {
                    continue;
                }
                $renglones[] = ['credito_id' => $conCreditoId ? $creditoId : null, 'numero_contrato' => $contrato, 'concepto' => $concepto, 'saldo_origen' => (string) $o, 'saldo_corelana' => (string) $c];
                $totOrigen[$concepto] = ($totOrigen[$concepto] ?? $cero)->plus($o);
                $totCore[$concepto] = ($totCore[$concepto] ?? $cero)->plus($c);
                $sumaO = $sumaO->plus($o);
                $sumaC = $sumaC->plus($c);
            }
            $renglones[] = ['credito_id' => $conCreditoId ? $creditoId : null, 'numero_contrato' => $contrato, 'concepto' => 'total', 'saldo_origen' => (string) $sumaO, 'saldo_corelana' => (string) $sumaC];
        }
        $granO = $granC = $cero;
        foreach (array_unique([...array_keys($totOrigen), ...array_keys($totCore)]) as $concepto) {
            $o = $totOrigen[$concepto] ?? $cero;
            $c = $totCore[$concepto] ?? $cero;
            $renglones[] = ['credito_id' => null, 'numero_contrato' => null, 'concepto' => $concepto, 'saldo_origen' => (string) $o, 'saldo_corelana' => (string) $c];
            $granO = $granO->plus($o);
            $granC = $granC->plus($c);
        }
        $renglones[] = ['credito_id' => null, 'numero_contrato' => null, 'concepto' => 'total', 'saldo_origen' => (string) $granO, 'saldo_corelana' => (string) $granC];

        return $renglones;
    }

    /**
     * Reemplaza la conciliación de la etapa (los renglones son un informe regenerable, no un registro financiero).
     *
     * @param  list<array{credito_id: int|null, numero_contrato: string|null, concepto: string, saldo_origen: string, saldo_corelana: string}>  $renglones
     * @return array{creditos: int, con_diferencia: int, diferencia_total: string}
     */
    public function guardar(LoteMigracion $lote, string $etapa, array $renglones): array
    {
        DB::table('conciliaciones_migracion')->where('empresa_id', $lote->empresa_id)->where('lote_id', $lote->id)->where('etapa', $etapa)->delete();
        $ahora = Carbon::now();
        $filas = array_map(fn (array $r) => $r + ['empresa_id' => $lote->empresa_id, 'lote_id' => $lote->id, 'etapa' => $etapa, 'created_at' => $ahora], $renglones);
        foreach (array_chunk($filas, 500) as $parte) {
            DB::table('conciliaciones_migracion')->insert($parte);
        }

        return $this->resumen($lote, $etapa);
    }

    /** @return array{creditos: int, con_diferencia: int, diferencia_total: string} */
    public function resumen(LoteMigracion $lote, string $etapa): array
    {
        $base = DB::table('conciliaciones_migracion')->where('empresa_id', $lote->empresa_id)->where('lote_id', $lote->id)->where('etapa', $etapa);
        $creditos = (clone $base)->whereNotNull('numero_contrato')->where('concepto', 'total')->count();
        $conDiferencia = (clone $base)->whereNotNull('numero_contrato')->where('estado', 'diferencia')->distinct()->count('numero_contrato');
        $total = (clone $base)->whereNull('numero_contrato')->where('concepto', 'total')->value('diferencia');

        return ['creditos' => $creditos, 'con_diferencia' => $conDiferencia, 'diferencia_total' => Decimal::texto((string) ($total ?? '0'))];
    }
}
