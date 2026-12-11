<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Efectividad de cobranza (paridad Lendus "Reporte de Ingresos de Cobranza" / V12.9.4, docs/cobranza.md §5).
 *
 * Cobrado = importes aplicados a capital + interés ordinario + IVA del interés (clase PAGO y DESCUENTO, con sus
 * reversos negativos) a cuotas con vencimiento ≤ fin del periodo (los adelantos a cuotas futuras no cuentan).
 *   Fuente 1: aplicaciones_pago (Pagos) cuando el pago tiene aplicaciones (tramo S/A/V ya calculado).
 *   Fuente 2: detalles_movimiento_credito de Créditos para movimientos sin aplicaciones de Pagos.
 * Tramo: S si fecha_valor ≤ vencimiento de la cuota (+ días de tolerancia del periodo); V si fecha_valor >
 *   vencimiento del contrato; si no, A.
 * Periodo destino (ADR 0005): un cobro cuenta en el periodo que contiene su fecha_valor, salvo que ese periodo
 *   ya estuviera cerrado cuando se registró: entonces cuenta en el primer periodo posterior que seguía abierto.
 * Atribución: gestor = gestor operativo (quien cobró; volante si cubría) o, en su defecto, operado_por;
 *   ruta = ruta del pago; sucursal = sucursal del crédito. Meta: metas_cobranza (foto al abrir).
 * Porcentajes = cobrado ÷ meta en fracción a 12 decimales (nulos si meta = 0); mora = meta − cobrado.
 */
final class CalculadoraEfectividad
{
    public const CATEGORIAS = ['capital', 'interes_ordinario', 'iva_interes_ordinario'];

    /**
     * @return list<array{alcance_tipo: string, alcance_id: int, monto_meta: string, cobrado_sano: string, cobrado_atraso: string, cobrado_vencido: string, cobrado_total: string, porcentaje_sano: ?string, porcentaje_atraso: ?string, porcentaje_vencido: ?string, porcentaje_efectividad: ?string, mora: string, contratos_meta: int, contratos_cobrados: int}>
     */
    public function calcular(PeriodoCobranza $periodo, ?AlcanceMeta $soloAlcance = null): array
    {
        $cobros = $this->cobros($periodo);
        $metas = DB::table('metas_cobranza')->where('empresa_id', $periodo->empresa_id)->where('periodo_id', $periodo->id)
            ->when($soloAlcance !== null, fn ($q) => $q->where('alcance_tipo', $soloAlcance?->value))->get();

        /** @var array<string, BigDecimal> $meta */
        $meta = [];
        /** @var array<string, int> $contratosMeta */
        $contratosMeta = [];
        /** @var array<string, array{S: BigDecimal, A: BigDecimal, V: BigDecimal}> $tramos */
        $tramos = [];
        /** @var array<string, array<int, BigDecimal>> $porCredito */
        $porCredito = [];
        $cero = BigDecimal::zero();
        foreach ($metas as $m) {
            $k = $m->alcance_tipo.':'.$m->alcance_id;
            $meta[$k] = Decimal::de((string) $m->monto_meta);
            $contratosMeta[$k] = (int) $m->contratos;
        }
        foreach ($cobros as $c) {
            $monto = Decimal::de((string) $c->monto);
            $tramo = in_array($c->tramo, ['S', 'A', 'V'], true) ? $c->tramo : 'A';
            foreach ([AlcanceMeta::Gestor->value => $c->gestor_id, AlcanceMeta::Ruta->value => $c->ruta_id, AlcanceMeta::Sucursal->value => $c->sucursal_id] as $tipo => $id) {
                if ($id === null || ($soloAlcance !== null && $soloAlcance->value !== $tipo)) {
                    continue;
                }
                $k = $tipo.':'.$id;
                $tramos[$k] ??= ['S' => $cero, 'A' => $cero, 'V' => $cero];
                $tramos[$k][$tramo] = $tramos[$k][$tramo]->plus($monto);
                $porCredito[$k][(int) $c->credito_id] = ($porCredito[$k][(int) $c->credito_id] ?? $cero)->plus($monto);
            }
        }

        $filas = [];
        foreach (array_unique([...array_keys($meta), ...array_keys($tramos)]) as $k) {
            [$tipo, $id] = explode(':', (string) $k);
            $m = $meta[$k] ?? $cero;
            $t = $tramos[$k] ?? ['S' => $cero, 'A' => $cero, 'V' => $cero];
            $total = $t['S']->plus($t['A'])->plus($t['V']);
            $pct = fn (BigDecimal $v): ?string => $m->isGreaterThan('0.005') ? (string) $v->dividedBy($m, 12, RoundingMode::HalfUp) : null;
            $filas[] = [
                'alcance_tipo' => $tipo,
                'alcance_id' => (int) $id,
                'monto_meta' => (string) $m->toScale(2),
                'cobrado_sano' => (string) $t['S']->toScale(2),
                'cobrado_atraso' => (string) $t['A']->toScale(2),
                'cobrado_vencido' => (string) $t['V']->toScale(2),
                'cobrado_total' => (string) $total->toScale(2),
                'porcentaje_sano' => $pct($t['S']),
                'porcentaje_atraso' => $pct($t['A']),
                'porcentaje_vencido' => $pct($t['V']),
                'porcentaje_efectividad' => $pct($total),
                'mora' => (string) $m->minus($total)->toScale(2),
                'contratos_meta' => $contratosMeta[$k] ?? 0,
                'contratos_cobrados' => count(array_filter($porCredito[$k] ?? [], fn (BigDecimal $v) => $v->isPositive())),
            ];
        }
        usort($filas, fn ($x, $y) => [$x['alcance_tipo'], $x['alcance_id']] <=> [$y['alcance_tipo'], $y['alcance_id']]);

        return $filas;
    }

    /**
     * Renglones de cobro que caen en el periodo, ya clasificados.
     *
     * @return list<\stdClass> credito_id, gestor_id, ruta_id, sucursal_id, tramo (S|A|V), monto
     */
    public function cobros(PeriodoCobranza $periodo): array
    {
        $e = $periodo->empresa_id;
        $tol = $periodo->dias_tolerancia_sano;
        $cats = "'".implode("','", self::CATEGORIAS)."'";
        $destino = '(SELECT CASE
                        WHEN pv.id IS NULL OR pv.cerrado_en IS NULL OR x.registrado_en < pv.cerrado_en THEN pv.id
                        ELSE (SELECT q.id FROM periodos_cobranza q WHERE q.empresa_id = :e2 AND q.desde > pv.hasta
                                AND (q.cerrado_en IS NULL OR q.cerrado_en > x.registrado_en) ORDER BY q.desde LIMIT 1)
                     END
                FROM (SELECT 1) uno
                LEFT JOIN periodos_cobranza pv ON pv.empresa_id = :e3 AND x.fecha_valor BETWEEN pv.desde AND pv.hasta)';

        $sql = "
            WITH fuente AS (
                SELECT a.credito_id, COALESCE(a.gestor_operativo_id, p.operado_por) AS gestor_id, p.ruta_id, c.sucursal_id,
                       a.fecha_valor, a.registrado_en, a.monto,
                       CASE WHEN a.tramo = 'A' AND COALESCE(a.dias_vencido_cuota, 0) <= :tol1 THEN 'S' ELSE a.tramo END AS tramo
                  FROM aplicaciones_pago a
                  JOIN pagos p ON p.id = a.pago_id
                  JOIN creditos c ON c.id = a.credito_id
                 WHERE a.empresa_id = :e4 AND a.categoria IN ({$cats})
                   AND a.clase_transaccion IN ('PAGO','DESCUENTO','REVERSO')
                   AND a.fecha_cuota IS NOT NULL AND a.fecha_cuota <= :hasta1 AND a.fecha_valor <= :hasta2
                UNION ALL
                SELECT m.credito_id, COALESCE(o.operado_por, m.operado_por), COALESCE(o.ruta_id, m.ruta_id), c.sucursal_id,
                       m.fecha_valor, m.registrado_en, d.monto,
                       CASE WHEN COALESCE(o.fecha_valor, m.fecha_valor) <= cu.fecha_vencimiento + :tol2 * INTERVAL '1 day' THEN 'S'
                            WHEN COALESCE(o.fecha_valor, m.fecha_valor) > c.fecha_vencimiento THEN 'V'
                            ELSE 'A' END
                  FROM detalles_movimiento_credito d
                  JOIN movimientos_credito m ON m.id = d.movimiento_id
                  LEFT JOIN movimientos_credito o ON o.id = m.movimiento_reversado_id
                  JOIN cuotas cu ON cu.id = d.cuota_id
                  JOIN creditos c ON c.id = d.credito_id
                 WHERE d.empresa_id = :e5 AND d.efecto = 'pago' AND d.categoria IN ({$cats})
                   AND cu.fecha_vencimiento <= :hasta3 AND m.fecha_valor <= :hasta4
                   AND ((m.tipo = 'pago' AND COALESCE(m.clase_transaccion, 'PAGO') IN ('PAGO','DESCUENTO'))
                        OR (m.tipo = 'reverso' AND o.tipo = 'pago' AND COALESCE(o.clase_transaccion, 'PAGO') IN ('PAGO','DESCUENTO')))
                   AND NOT EXISTS (SELECT 1 FROM pagos pp JOIN aplicaciones_pago ap ON ap.pago_id = pp.id
                                    WHERE pp.empresa_id = :e6 AND pp.movimiento_credito_uuid = COALESCE(o.uuid, m.uuid))
            )
            SELECT x.credito_id, x.gestor_id, x.ruta_id, x.sucursal_id, x.tramo, x.monto
              FROM fuente x
             WHERE {$destino} = :periodo
               AND (:cerrado_en::timestamptz IS NULL OR x.registrado_en < :cerrado_en2::timestamptz)
             ORDER BY x.credito_id";

        $cerrado = $periodo->cerrado_en?->toIso8601String();

        return array_values(DB::select($sql, [
            'tol1' => $tol, 'tol2' => $tol, 'e2' => $e, 'e3' => $e, 'e4' => $e, 'e5' => $e, 'e6' => $e,
            'hasta1' => $periodo->hasta->toDateString(), 'hasta2' => $periodo->hasta->toDateString(),
            'hasta3' => $periodo->hasta->toDateString(), 'hasta4' => $periodo->hasta->toDateString(),
            'periodo' => $periodo->id, 'cerrado_en' => $cerrado, 'cerrado_en2' => $cerrado,
        ]));
    }
}
