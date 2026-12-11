<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Reportes\Datos\ContextoReporte;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Consulta base de gastos para los reportes de Reportes (solo lectura, conexión de reportes).
 * gastos_detallado, gastos_por_caja y opex_por_periodo necesitan orden por grupos (subtotales en streaming)
 * y cursor del servidor, por eso consultan aquí; costo_por_colaborador / costo_por_sucursal delegan en
 * ConsultasGastos (atribución directa + prorrateos) porque su resultado es pequeño.
 */
final class ConsultaGastosReporte
{
    public static function base(ContextoReporte $contexto, CarbonImmutable $desde, CarbonImmutable $hasta, bool $soloAplicados): Builder
    {
        return $contexto->db()->table('gastos as g')
            ->join('sucursales as s', 's.id', '=', 'g.sucursal_id')
            ->join('categorias_gasto as c', 'c.id', '=', 'g.categoria_id')
            ->join('clasificaciones_gasto as cl', 'cl.id', '=', 'g.clasificacion_id')
            ->where('g.empresa_id', $contexto->empresaId)
            ->whereBetween('g.fecha_gasto', [$desde->toDateString(), $hasta->toDateString()])
            ->when($soloAplicados, fn (Builder $q) => $q->whereIn('g.estado', EstadoGasto::valoresAplicados()), fn (Builder $q) => $q->where('g.estado', '<>', EstadoGasto::Borrador->value))
            ->when($contexto->sucursales !== null, fn (Builder $q) => $q->whereIn('g.sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales));
    }

    /** Agregados estándar de costo (montos exactos en PostgreSQL, devueltos como texto). */
    public static function agregados(Builder $consulta): Builder
    {
        return $consulta->selectRaw('COUNT(*) AS gastos')
            ->selectRaw('SUM(g.total)::text AS total')
            ->selectRaw('SUM(g.monto_empleado)::text AS monto_empleado')
            ->selectRaw('SUM(g.monto_empresa)::text AS monto_empresa')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_opex), 0)::text AS opex')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_ebitda), 0)::text AS ebitda')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE NOT cl.cuenta_para_opex), 0)::text AS excluido_opex');
    }
}
