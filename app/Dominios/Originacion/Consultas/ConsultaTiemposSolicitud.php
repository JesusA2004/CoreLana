<?php

namespace App\Dominios\Originacion\Consultas;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Métricas de tiempos por estado a partir de historial_estado_solicitud (LEAD sobre ocurrido_en).
 * Para cada estado: número de estancias, horas promedio, mediana (p50) y p90. La estancia en el
 * estado actual de una solicitud abierta se mide hasta "ahora".
 *
 * Usa por omisión la conexión 'reportes' (réplica de solo lectura); las pruebas pasan la conexión
 * por omisión porque la réplica no ve la transacción de RefreshDatabase.
 */
final class ConsultaTiemposSolicitud
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @param  array{desde?: string|null, hasta?: string|null, sucursal_id?: int|null, producto_crediticio_id?: int|null}  $filtros
     * @return list<array{estado: string, estancias: int, horas_promedio: string, horas_p50: string, horas_p90: string}>
     */
    public function porEstado(array $filtros = [], ?string $conexion = 'reportes'): array
    {
        $empresaId = $this->contexto->idRequerido();
        $condiciones = ['s.empresa_id = ?'];
        $parametros = [$empresaId];
        foreach (['sucursal_id' => 's.sucursal_id = ?', 'producto_crediticio_id' => 's.producto_crediticio_id = ?', 'desde' => 's.fecha_solicitud >= ?', 'hasta' => 's.fecha_solicitud <= ?'] as $clave => $sql) {
            if (! empty($filtros[$clave])) {
                $condiciones[] = $sql;
                $parametros[] = $filtros[$clave];
            }
        }
        $donde = implode(' AND ', $condiciones);

        $filas = DB::connection($conexion)->select(<<<SQL
            WITH estancias AS (
                SELECT h.estado_nuevo AS estado,
                       EXTRACT(EPOCH FROM (COALESCE(LEAD(h.ocurrido_en) OVER (PARTITION BY h.solicitud_credito_id ORDER BY h.ocurrido_en, h.id), now()) - h.ocurrido_en)) / 3600.0 AS horas,
                       s.estado AS estado_actual,
                       LEAD(h.id) OVER (PARTITION BY h.solicitud_credito_id ORDER BY h.ocurrido_en, h.id) AS siguiente
                  FROM historial_estado_solicitud h
                  JOIN solicitudes_credito s ON s.id = h.solicitud_credito_id AND s.empresa_id = h.empresa_id
                 WHERE {$donde}
            )
            SELECT estado,
                   count(*) AS estancias,
                   round(avg(horas)::numeric, 2) AS horas_promedio,
                   round((percentile_cont(0.5) WITHIN GROUP (ORDER BY horas))::numeric, 2) AS horas_p50,
                   round((percentile_cont(0.9) WITHIN GROUP (ORDER BY horas))::numeric, 2) AS horas_p90
              FROM estancias
             WHERE siguiente IS NOT NULL
                OR estado NOT IN ('rechazada','rechazada_por_cliente','cancelada','expirada','lista_para_desembolso')
             GROUP BY estado
             ORDER BY estado
        SQL, $parametros);

        $resultado = [];
        foreach ($filas as $fila) {
            $f = (array) $fila;
            $resultado[] = [
                'estado' => (string) $f['estado'],
                'estancias' => (int) $f['estancias'],
                'horas_promedio' => (string) $f['horas_promedio'],
                'horas_p50' => (string) $f['horas_p50'],
                'horas_p90' => (string) $f['horas_p90'],
            ];
        }

        return $resultado;
    }
}
