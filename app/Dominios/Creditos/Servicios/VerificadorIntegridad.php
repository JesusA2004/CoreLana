<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Conciliación libro ↔ proyección (empresa en contexto, solo lectura):
 *  1. conceptos_cuota.{exigible,pagado,condonado,ajustado} = Σ detalles por efecto (cargo, pago,
 *     condonacion, ajuste) del concepto.
 *  2. saldos_credito.saldo_total = Σ conceptos_cuota.saldo; saldo_a_favor = Σ detalles saldo_a_favor.
 *  3. saldos_credito_conceptos.saldo = Σ conceptos_cuota.saldo por categoría.
 *  4. conceptos_cuota.devengado (interés) = Σ devengos.monto de la cuota.
 *  5. movimientos_credito.monto_aplicado = |Σ detalles pago+condonacion| del movimiento.
 */
final class VerificadorIntegridad
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @return list<array{credito_id: int, tipo: string, esperado: string, actual: string}>
     */
    public function verificar(?int $creditoId = null): array
    {
        $e = $this->contexto->idRequerido();
        $filtro = $creditoId !== null ? ' AND x.credito_id = '.(int) $creditoId : '';
        $consultas = [
            'concepto' => "SELECT x.credito_id, 'concepto '||x.id AS tipo,
                    (COALESCE(d.cargo,0)||'/'||COALESCE(d.pago,0)||'/'||COALESCE(d.cond,0)||'/'||COALESCE(d.aj,0)) AS esperado,
                    (x.exigible||'/'||x.pagado||'/'||x.condonado||'/'||x.ajustado) AS actual
                FROM conceptos_cuota x
                LEFT JOIN (SELECT concepto_cuota_id,
                        SUM(monto) FILTER (WHERE efecto='cargo') cargo, SUM(monto) FILTER (WHERE efecto='pago') pago,
                        SUM(monto) FILTER (WHERE efecto='condonacion') cond, SUM(monto) FILTER (WHERE efecto='ajuste') aj
                      FROM detalles_movimiento_credito WHERE empresa_id = :e1 AND concepto_cuota_id IS NOT NULL GROUP BY concepto_cuota_id) d ON d.concepto_cuota_id = x.id
                WHERE x.empresa_id = :e2 {$filtro}
                  AND (x.exigible <> COALESCE(d.cargo,0) OR x.pagado <> COALESCE(d.pago,0) OR x.condonado <> COALESCE(d.cond,0) OR x.ajustado <> COALESCE(d.aj,0))",
            'saldo' => "SELECT x.credito_id, 'saldo_total' AS tipo, COALESCE(c.s,0)::text AS esperado, x.saldo_total::text AS actual
                FROM saldos_credito x LEFT JOIN (SELECT credito_id, SUM(saldo) s FROM conceptos_cuota WHERE empresa_id = :e1 GROUP BY credito_id) c ON c.credito_id = x.credito_id
                WHERE x.empresa_id = :e2 {$filtro} AND x.saldo_total <> COALESCE(c.s,0)",
            'a_favor' => "SELECT x.credito_id, 'saldo_a_favor' AS tipo, COALESCE(d.s,0)::text AS esperado, x.saldo_a_favor::text AS actual
                FROM saldos_credito x LEFT JOIN (SELECT credito_id, SUM(monto) s FROM detalles_movimiento_credito WHERE empresa_id = :e1 AND efecto='saldo_a_favor' GROUP BY credito_id) d ON d.credito_id = x.credito_id
                WHERE x.empresa_id = :e2 {$filtro} AND x.saldo_a_favor <> COALESCE(d.s,0)",
            'categoria' => "SELECT x.credito_id, 'categoria '||x.categoria AS tipo, COALESCE(c.s,0)::text AS esperado, x.saldo::text AS actual
                FROM saldos_credito_conceptos x LEFT JOIN (SELECT credito_id, categoria, SUM(saldo) s FROM conceptos_cuota WHERE empresa_id = :e1 GROUP BY credito_id, categoria) c ON c.credito_id = x.credito_id AND c.categoria = x.categoria
                WHERE x.empresa_id = :e2 {$filtro} AND x.saldo <> COALESCE(c.s,0)",
            'devengo' => "SELECT x.credito_id, 'devengo cuota '||x.cuota_id AS tipo, COALESCE(d.s,0)::text AS esperado, x.devengado::text AS actual
                FROM conceptos_cuota x LEFT JOIN (SELECT cuota_id, SUM(monto) s FROM devengos WHERE empresa_id = :e1 AND tipo='interes' GROUP BY cuota_id) d ON d.cuota_id = x.cuota_id
                WHERE x.empresa_id = :e2 {$filtro} AND x.categoria = 'interes_ordinario' AND x.devengado <> COALESCE(d.s,0)",
            'aplicado' => "SELECT x.credito_id, 'movimiento '||x.id AS tipo, COALESCE(ABS(d.s),0)::text AS esperado, x.monto_aplicado::text AS actual
                FROM movimientos_credito x LEFT JOIN (SELECT movimiento_id, SUM(monto) s FROM detalles_movimiento_credito WHERE empresa_id = :e1 AND efecto IN ('pago','condonacion') GROUP BY movimiento_id) d ON d.movimiento_id = x.id
                WHERE x.empresa_id = :e2 {$filtro} AND x.monto_aplicado <> COALESCE(ABS(d.s),0)",
        ];
        $diferencias = [];
        foreach ($consultas as $sql) {
            foreach (DB::select($sql, ['e1' => $e, 'e2' => $e]) as $f) {
                $diferencias[] = ['credito_id' => (int) $f->credito_id, 'tipo' => (string) $f->tipo, 'esperado' => (string) $f->esperado, 'actual' => (string) $f->actual];
            }
        }

        return $diferencias;
    }
}
