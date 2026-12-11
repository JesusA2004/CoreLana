<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Reportes;

use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use App\Dominios\Reportes\Enums\TipoCorte;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Corte de cobranza de los pagos (ADR 0005). A diferencia de la base por registrado_en, un pago entra
 * al corte cuando se APLICA (aplicado_en): un pago en revisión no se reporta hasta resolverse y lo toma
 * el corte abierto en ese momento. El trigger pagos_proteger permite corte_id solo NULL → valor.
 */
final class FuenteCortePagos implements FuenteMovimientosCorte
{
    public const LOTE = 5000;

    public function clave(): string
    {
        return 'pagos.pagos';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cobranza;
    }

    public function asignarCorte(int $empresaId, int $corteId, CarbonImmutable $hastaInstante): int
    {
        $total = 0;
        do {
            $n = DB::transaction(fn () => DB::update(
                'UPDATE pagos SET corte_id = ? WHERE id IN (
                    SELECT id FROM pagos WHERE empresa_id = ? AND corte_id IS NULL AND aplicado_en IS NOT NULL AND aplicado_en <= ?
                    ORDER BY id LIMIT ? FOR UPDATE)',
                [$corteId, $empresaId, $hastaInstante->toIso8601String(), self::LOTE],
            ));
            $total += $n;
        } while ($n === self::LOTE);

        return $total;
    }
}
