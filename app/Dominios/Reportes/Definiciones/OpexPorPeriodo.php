<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Permisos;
use Illuminate\Database\Query\Builder;

/**
 * OPEX por periodo de reporte (calendario P01–P13, mes natural, semanal…) y sucursal, sobre gastos
 * aplicados por fecha_gasto. Parámetros: calendario (uuid, por omisión el principal) y anio.
 */
final class OpexPorPeriodo extends DefinicionReporteBase
{
    public function clave(): string
    {
        return 'opex_por_periodo';
    }

    public function nombre(): string
    {
        return 'OPEX por periodo';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_OPEX_POR_PERIODO;
    }

    public function reglas(): array
    {
        return [
            'calendario' => ['nullable', 'uuid'],
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'sucursales' => ['nullable', 'array', 'max:500'],
            'sucursales.*' => ['uuid'],
        ];
    }

    public function columnas(): array
    {
        return [
            new Columna('periodo', 'Periodo', T::Codigo), new Columna('nombre_periodo', 'Nombre'), new Columna('desde', 'Desde', T::Fecha),
            new Columna('hasta', 'Hasta', T::Fecha), new Columna('sucursal', 'Sucursal'), new Columna('gastos', 'Gastos', T::Entero, false),
            new Columna('monto_empresa', 'Costo empresa', T::Monto), new Columna('opex', 'OPEX', T::Monto),
            new Columna('ebitda', 'Cuenta para EBITDA', T::Monto), new Columna('excluido_opex', 'Excluido de OPEX', T::Monto),
        ];
    }

    public function ordenables(): array
    {
        return ['periodo', 'sucursal'];
    }

    public function disenoPredeterminado(): array
    {
        return ['columnas' => array_map(fn (Columna $c) => $c->clave, $this->columnas()), 'agrupar' => ['periodo'], 'orden' => [['sucursal', 'asc']]];
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $calendario = $contexto->parametro('calendario');
        $calendarioId = $contexto->db()->table('calendarios_reporte')->where('empresa_id', $contexto->empresaId)
            ->when(is_string($calendario), fn ($q) => $q->where('uuid', $calendario), fn ($q) => $q->where('es_principal', true))
            ->value('id');
        if ($calendarioId === null) {
            throw new ErrorReportes('calendario_inexistente', 'No hay calendario de reporte (indique uno o configure el principal).');
        }

        $q = $contexto->db()->table('periodos_reporte as p')
            ->join('gastos as g', function ($j) {
                $j->on('g.empresa_id', '=', 'p.empresa_id')->whereRaw('g.fecha_gasto BETWEEN p.desde AND p.hasta');
            })
            ->join('sucursales as s', 's.id', '=', 'g.sucursal_id')
            ->join('clasificaciones_gasto as cl', 'cl.id', '=', 'g.clasificacion_id')
            ->where('p.empresa_id', $contexto->empresaId)
            ->where('p.calendario_id', $calendarioId)
            ->where('p.anio', (int) $contexto->parametro('anio'))
            ->whereIn('g.estado', EstadoGasto::valoresAplicados())
            ->when($contexto->sucursales !== null, fn (Builder $b) => $b->whereIn('g.sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales))
            ->selectRaw('p.clave AS periodo, p.numero, p.nombre AS nombre_periodo, p.desde, p.hasta, s.nombre AS sucursal')
            ->selectRaw('COUNT(*) AS gastos, SUM(g.monto_empresa)::text AS monto_empresa')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_opex), 0)::text AS opex')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_ebitda), 0)::text AS ebitda')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE NOT cl.cuenta_para_opex), 0)::text AS excluido_opex')
            ->groupBy('p.clave', 'p.numero', 'p.nombre', 'p.desde', 'p.hasta', 's.nombre');
        $direccionSucursal = 'asc';
        foreach ($contexto->orden as [$columna, $direccion]) {
            if ($columna === 'sucursal') {
                $direccionSucursal = $direccion;
            }
        }
        $q->orderBy('p.numero')->orderBy('s.nombre', $direccionSucursal === 'desc' ? 'desc' : 'asc');

        foreach ($this->cursorServidor($contexto->db(), $q) as $f) {
            yield [
                'periodo' => (string) $f['periodo'], 'nombre_periodo' => (string) $f['nombre_periodo'],
                'desde' => substr((string) $f['desde'], 0, 10), 'hasta' => substr((string) $f['hasta'], 0, 10),
                'sucursal' => (string) $f['sucursal'], 'gastos' => (int) $f['gastos'], 'monto_empresa' => (string) $f['monto_empresa'],
                'opex' => (string) $f['opex'], 'ebitda' => (string) $f['ebitda'], 'excluido_opex' => (string) $f['excluido_opex'],
            ];
        }
    }
}
