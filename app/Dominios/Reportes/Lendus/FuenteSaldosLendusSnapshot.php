<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Lendus;

use App\Dominios\Reportes\Contratos\FuenteSaldosLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna;
use App\Dominios\Reportes\Servicios\EquivalenciasLendus;
use App\Dominios\Reportes\Servicios\ResolutorCorte;
use Illuminate\Database\Query\Builder;

/**
 * Analítico de saldos desde snapshots_cartera de un corte de cartera cerrado (keyset por id en lotes,
 * sobre la partición de la fecha de corte). SI/NO al estilo Lendus, columna 156 derivada de
 * `dispersado`, estatus/periodicidad/origen traducidos con equivalencias_lendus y PII enmascarada sin
 * el permiso reportes.exportacion_lendus.pii.
 */
final class FuenteSaldosLendusSnapshot implements FuenteSaldosLendus
{
    public const COLUMNAS_PII = ['telefono', 'direccion', 'direccion_negocio', 'direccion_aval', 'telefono_aval', 'rfc_promotor', 'latitud', 'longitud'];

    private const TRADUCCIONES = ['estatus' => 'estado_credito', 'substatus' => 'subestado_credito', 'periodicidad' => 'frecuencia', 'origen_credito' => 'origen_credito', 'tipo_credito' => 'tipo_credito', 'tipo_cliente' => 'tipo_cliente'];

    public function contar(ContextoReporte $contexto): int
    {
        $corte = ResolutorCorte::cerrado($contexto, (string) $contexto->parametro('corte'), 'cartera');

        return $this->consulta($contexto, $corte->id, $corte->fecha_corte)->count();
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $corte = ResolutorCorte::cerrado($contexto, (string) $contexto->parametro('corte'), 'cartera');
        $columnas = LayoutsLendus::columnasSnapshotCartera();
        $equivalencias = new EquivalenciasLendus($contexto);
        $ultimo = 0;
        do {
            $lote = $this->consulta($contexto, $corte->id, $corte->fecha_corte)
                ->where('id', '>', $ultimo)->orderBy('id')->limit(1000)
                ->get(array_merge(['id'], array_keys($columnas)));
            foreach ($lote as $f) {
                $ultimo = (int) $f->id;
                $fila = [];
                foreach ($columnas as $clave => $tipo) {
                    $valor = $f->{$clave};
                    $fila[$clave] = match (true) {
                        $valor === null => null,
                        $tipo === TipoColumna::SiNo => (bool) $valor ? 'SI' : 'NO',
                        isset(self::TRADUCCIONES[$clave]) => $equivalencias->traducir(self::TRADUCCIONES[$clave], (string) $valor),
                        default => is_scalar($valor) ? (string) $valor : null,
                    };
                }
                if (! $contexto->puedeVerPii) {
                    foreach (self::COLUMNAS_PII as $pii) {
                        if (is_string($fila[$pii]) && $fila[$pii] !== '') {
                            $fila[$pii] = self::enmascarar($fila[$pii]);
                        }
                    }
                }
                $fila['fecha_dispersion_si_no'] = $f->dispersado === null ? null : ((bool) $f->dispersado ? 'SI' : 'NO');

                yield $fila;
            }
        } while (count($lote) === 1000);
    }

    public static function enmascarar(string $valor): string
    {
        $largo = mb_strlen($valor);

        return $largo <= 4 ? '****' : str_repeat('*', $largo - 4).mb_substr($valor, -4);
    }

    private function consulta(ContextoReporte $contexto, int $corteId, string $fecha): Builder
    {
        return $contexto->db()->table('snapshots_cartera')
            ->where('empresa_id', $contexto->empresaId)
            ->where('corte_id', $corteId)
            ->where('fecha_corte', $fecha)
            ->when($contexto->sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales));
    }
}
