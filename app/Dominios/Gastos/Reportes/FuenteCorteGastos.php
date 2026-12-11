<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Asigna los gastos APLICADOS (pagado, comprobado o reversado) al corte CONTABLE al cerrarlo (ADR 0005).
 * El instante que cuenta es `pagado_en` (cuándo se aplicó el egreso), no el de captura del borrador: un
 * gasto pagado después del cierre, aunque su fecha_gasto sea anterior, se reporta en el siguiente corte.
 * Los borradores, solicitados, autorizados, rechazados y cancelados nunca reciben corte.
 * El trigger gastos_validar solo permite corte_id NULL → valor en gastos aplicados y sin otros cambios.
 */
final class FuenteCorteGastos extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'gastos.gastos';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Contable;
    }

    protected function tabla(): string
    {
        return 'gastos';
    }

    public function asignarCorte(int $empresaId, int $corteId, CarbonImmutable $hastaInstante): int
    {
        $total = 0;
        do {
            $n = DB::transaction(fn () => DB::update(
                "UPDATE gastos SET corte_id = ? WHERE id IN (
                    SELECT id FROM gastos WHERE empresa_id = ? AND corte_id IS NULL
                       AND estado IN ('pagado','comprobado','reversado') AND pagado_en <= ?
                    ORDER BY id LIMIT ? FOR UPDATE)",
                [$corteId, $empresaId, $hastaInstante->toIso8601String(), $this->tamanoLote()],
            ));
            $total += $n;
        } while ($n === $this->tamanoLote());

        return $total;
    }
}
