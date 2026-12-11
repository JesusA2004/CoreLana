<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Enums\TipoColumna;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Modelos\Corte;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ayuda para ProveedorSnapshotCorte de cartera: reemplaza (idempotente) las filas de snapshots_cartera
 * de un corte en `cerrando`, insertando por lotes y validando columnas. Crea la partición mensual si
 * falta. Devuelve filas y sumas de control.
 */
final class EscritorSnapshotCartera
{
    public const LOTE = 500;

    private const LLAVES = [
        'credito_id', 'credito_uuid', 'cliente_id', 'region_id', 'zona_id', 'sucursal_id', 'nodo_id', 'producto_id',
        'promotor_colaborador_id', 'gestor_colaborador_id', 'fuente_fondeo_id', 'estado_credito', 'bucket', 'cartera_vencida',
        'interes_devengado_acumulado', 'moratorio_devengado_acumulado', 'incluir_en_mora', 'datos_extra',
    ];

    /**
     * @param  iterable<int, array<string, mixed>>  $filas
     * @return array{filas: int, sumas: array<string, string>}
     */
    public function reemplazar(Corte $corte, iterable $filas): array
    {
        $permitidas = array_flip(array_merge(self::LLAVES, array_keys(LayoutsLendus::columnasSnapshotCartera())));
        $fecha = $corte->fecha_corte->toDateString();
        DB::select('SELECT reportes_crear_particion_snapshots(?::date)', [$fecha]);
        DB::table('snapshots_cartera')->where('corte_id', $corte->id)->where('fecha_corte', $fecha)->delete();

        $lote = [];
        $n = 0;
        $sumas = ['saldo_capital' => Decimal::cero(), 'saldo_actual' => Decimal::cero(), 'cartera_vencida' => Decimal::cero()];
        foreach ($filas as $fila) {
            if (! isset($fila['credito_id'])) {
                throw new InvalidArgumentException('Cada fila de snapshot requiere credito_id.');
            }
            $extra = array_diff_key($fila, $permitidas);
            if ($extra !== []) {
                throw new InvalidArgumentException('Columnas desconocidas en snapshot: '.implode(', ', array_keys($extra)));
            }
            if (isset($fila['datos_extra']) && is_array($fila['datos_extra'])) {
                $fila['datos_extra'] = json_encode($fila['datos_extra'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            foreach ($sumas as $clave => $suma) {
                $sumas[$clave] = $suma->plus(Decimal::de(isset($fila[$clave]) ? (string) $fila[$clave] : '0'));
            }
            $lote[] = $fila + ['empresa_id' => $corte->empresa_id, 'corte_id' => $corte->id, 'fecha_corte' => $fecha];
            $n++;
            if (count($lote) >= self::LOTE) {
                $this->insertar($lote);
                $lote = [];
            }
        }
        $this->insertar($lote);

        return ['filas' => $n, 'sumas' => array_map(fn ($s) => Decimal::texto($s), $sumas)];
    }

    /**
     * @param  list<array<string, mixed>>  $lote
     */
    private function insertar(array $lote): void
    {
        if ($lote === []) {
            return;
        }
        // Normaliza llaves: todas las filas del lote con las mismas columnas.
        $columnas = array_keys(array_merge(...array_map(fn ($f) => array_fill_keys(array_keys($f), true), $lote)));
        $filas = array_map(function (array $f) use ($columnas) {
            $r = [];
            foreach ($columnas as $c) {
                $r[$c] = $f[$c] ?? null;
            }

            return $r;
        }, $lote);
        // Las columnas de monto son NOT NULL DEFAULT 0: un NULL explícito se convierte en 0.
        $tipos = LayoutsLendus::columnasSnapshotCartera();
        foreach ($filas as &$f) {
            foreach ($f as $c => $v) {
                if ($v === null && isset($tipos[$c]) && $tipos[$c] === TipoColumna::Monto) {
                    $f[$c] = '0';
                }
                if ($v === null && in_array($c, ['cartera_vencida', 'interes_devengado_acumulado', 'moratorio_devengado_acumulado'], true)) {
                    $f[$c] = '0';
                }
                if ($v === null && $c === 'bucket') {
                    $f[$c] = 'vigente';
                }
                if ($v === null && $c === 'incluir_en_mora') {
                    $f[$c] = true;
                }
            }
        }
        unset($f);
        DB::table('snapshots_cartera')->insert($filas);
    }
}
