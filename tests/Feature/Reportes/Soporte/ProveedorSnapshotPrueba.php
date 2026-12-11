<?php

declare(strict_types=1);

namespace Tests\Feature\Reportes\Soporte;

use App\Dominios\Reportes\Contratos\ProveedorSnapshotCorte;
use App\Dominios\Reportes\Datos\ResultadoSnapshot;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Servicios\EscritorSnapshotCartera;
use Illuminate\Support\Facades\DB;

/**
 * Snapshot falso: saldo_capital por crédito = Σ montos de los movimientos asignados a este corte o a
 * cortes anteriores (lo que «ya ocurrió» al cierre). Nunca lee movimientos sin corte.
 */
final class ProveedorSnapshotPrueba implements ProveedorSnapshotCorte
{
    public function clave(): string
    {
        return 'cartera_prueba';
    }

    public function tiposCorte(): array
    {
        return [TipoCorte::Cartera];
    }

    public function generar(Corte $corte): ResultadoSnapshot
    {
        $filas = DB::table('movs_prueba_corte as m')
            ->join('cortes as c', 'c.id', '=', 'm.corte_id')
            ->where('m.empresa_id', $corte->empresa_id)->where('c.secuencia', '<=', $corte->secuencia)->where('c.tipo', $corte->tipo->value)
            ->groupBy('m.credito_id')->orderBy('m.credito_id')
            ->selectRaw('m.credito_id, SUM(m.monto)::text AS saldo')->get();
        $r = app(EscritorSnapshotCartera::class)->reemplazar($corte, (function () use ($filas) {
            foreach ($filas as $f) {
                yield [
                    'credito_id' => (int) $f->credito_id, 'contrato' => 'CR-'.$f->credito_id, 'nombre_cliente' => 'Cliente '.$f->credito_id,
                    'oficina' => 'Centro', 'saldo_capital' => $f->saldo, 'saldo_actual' => $f->saldo, 'bucket' => 'vigente',
                ];
            }
        })());

        return new ResultadoSnapshot($r['filas'], $r['sumas']);
    }
}
