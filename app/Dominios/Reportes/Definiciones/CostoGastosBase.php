<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use Illuminate\Database\Query\Builder;

/**
 * Base de los reportes de costo agregados sobre gastos APLICADOS (pagado/comprobado) por fecha_gasto,
 * base monto_empresa (misma regla que ConsultasGastos::totalesKpi): gastos, total, parte empleado,
 * parte empresa, OPEX, EBITDA y excluido de OPEX según las banderas de la clasificación.
 */
abstract class CostoGastosBase extends DefinicionReporteBase
{
    /**
     * Columnas de dimensión (clave => [encabezado, expresión SQL]).
     *
     * @return array<literal-string, array{0: string, 1: literal-string}>
     */
    abstract protected function dimensiones(): array;

    /** Uniones adicionales para las dimensiones. */
    protected function unir(Builder $consulta, ContextoReporte $contexto): Builder
    {
        return $consulta;
    }

    public function reglas(): array
    {
        return RangoReporte::reglas();
    }

    public function columnas(): array
    {
        $columnas = [];
        foreach ($this->dimensiones() as $clave => [$encabezado]) {
            $columnas[] = new Columna($clave, $encabezado);
        }

        return array_merge($columnas, [
            new Columna('gastos', 'Gastos', T::Entero, false), new Columna('total', 'Total', T::Monto),
            new Columna('monto_empleado', 'Pagado por empleado', T::Monto), new Columna('monto_empresa', 'Costo empresa', T::Monto),
            new Columna('opex', 'OPEX', T::Monto), new Columna('ebitda', 'Cuenta para EBITDA', T::Monto),
            new Columna('excluido_opex', 'Excluido de OPEX', T::Monto),
        ]);
    }

    public function ordenables(): array
    {
        return array_merge(array_keys($this->dimensiones()), ['gastos', 'total', 'monto_empresa', 'opex']);
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);
        $dimensiones = $this->dimensiones();
        $q = $this->unir(ConsultaGastosReporte::base($contexto, $desde, $hasta, true), $contexto);
        foreach ($dimensiones as $clave => [, $expresion]) {
            $q->selectRaw("{$expresion} AS {$clave}")->groupByRaw($expresion);
        }
        ConsultaGastosReporte::agregados($q);
        $expresiones = array_map(fn (array $d) => $d[1], $dimensiones) + [
            'gastos' => 'COUNT(*)', 'total' => 'SUM(g.total)', 'monto_empresa' => 'SUM(g.monto_empresa)',
            'opex' => 'SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_opex)',
        ];
        foreach ($contexto->orden as [$columna, $direccion]) {
            if (isset($expresiones[$columna])) {
                $q->orderByRaw($expresiones[$columna].' '.($direccion === 'desc' ? 'DESC' : 'ASC').' NULLS LAST');
            }
        }
        foreach ($dimensiones as [, $expresion]) {
            $q->orderByRaw($expresion);
        }

        foreach ($this->cursorServidor($contexto->db(), $q) as $f) {
            $fila = [];
            foreach (array_keys($dimensiones) as $clave) {
                $fila[$clave] = $f[$clave];
            }
            foreach (['total', 'monto_empleado', 'monto_empresa', 'opex', 'ebitda', 'excluido_opex'] as $m) {
                $fila[$m] = (string) $f[$m];
            }
            $fila['gastos'] = (int) $f['gastos'];

            yield $fila;
        }
    }
}
