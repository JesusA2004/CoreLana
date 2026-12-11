<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Implementación genérica de FuenteMovimientosCorte para una tabla con empresa_id, registrado_en y
 * corte_id. Asigna por lotes de ids (cada lote en su propia transacción, sin bloquear la tabla):
 *   UPDATE t SET corte_id = :corte WHERE id IN (SELECT id FROM t WHERE empresa_id = :e AND corte_id IS NULL
 *          AND registrado_en <= :instante ORDER BY id LIMIT :lote FOR UPDATE)
 * Requiere índice (empresa_id, corte_id) (y BRIN por registrado_en en tablas grandes).
 * Uso por el dominio dueño:  final class FuenteMovimientosCaja extends FuenteMovimientosCorteTabla { ... }
 */
abstract class FuenteMovimientosCorteTabla implements FuenteMovimientosCorte
{
    public const LOTE = 5000;

    abstract protected function tabla(): string;

    protected function tamanoLote(): int
    {
        return self::LOTE;
    }

    public function asignarCorte(int $empresaId, int $corteId, CarbonImmutable $hastaInstante): int
    {
        $tabla = $this->tabla();
        $total = 0;
        do {
            $n = DB::transaction(fn () => DB::update(
                "UPDATE {$tabla} SET corte_id = ? WHERE id IN (
                    SELECT id FROM {$tabla} WHERE empresa_id = ? AND corte_id IS NULL AND registrado_en <= ?
                    ORDER BY id LIMIT ? FOR UPDATE)",
                [$corteId, $empresaId, $hastaInstante->toIso8601String(), $this->tamanoLote()],
            ));
            $total += $n;
        } while ($n === $this->tamanoLote());

        return $total;
    }
}
