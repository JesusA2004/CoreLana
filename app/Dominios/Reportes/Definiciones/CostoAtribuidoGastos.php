<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;
use Generator;

/**
 * Reportes de costo ATRIBUIDO que delegan en el dominio Gastos (ConsultasGastos::costoPorColaborador /
 * costoPorSucursal: atribución directa + renglones de prorrateo, base monto_empresa de gastos aplicados).
 * El resultado es pequeño (una fila por colaborador/sucursal), así que se ordena en memoria según el
 * diseño (los grupos primero) sin aritmética de punto flotante (comparación BigDecimal).
 */
abstract class CostoAtribuidoGastos extends DefinicionReporteBase
{
    /** @return array<string, string> clave => encabezado */
    abstract protected function dimensiones(): array;

    /**
     * @param  array{sucursales?: list<int>|null}  $filtros
     * @return Generator<int, array<string, mixed>>
     */
    abstract protected function consultar(ConsultasGastos $consultas, CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros): Generator;

    /**
     * @param  array<string, mixed>  $fila
     * @return array<string, mixed>
     */
    abstract protected function mapear(array $fila): array;

    /** @return list<string> */
    protected function montos(): array
    {
        return ['directo', 'prorrateado', 'total', 'opex', 'ebitda'];
    }

    public function reglas(): array
    {
        return RangoReporte::reglas() + ['solo_opex' => ['nullable', 'boolean']];
    }

    public function columnas(): array
    {
        $columnas = [];
        foreach ($this->dimensiones() as $clave => $encabezado) {
            $columnas[] = new Columna($clave, $encabezado);
        }
        $nombres = ['directo' => 'Atribución directa', 'prorrateado' => 'Prorrateado', 'total' => 'Costo total', 'opex' => 'OPEX', 'ebitda' => 'Cuenta para EBITDA', 'alcance_superior' => 'Gasto corporativo (zona/región/empresa)'];
        $columnas[] = new Columna('gastos', 'Gastos', T::Entero, false);
        foreach ($this->montos() as $m) {
            $columnas[] = new Columna($m, $nombres[$m], T::Monto);
        }

        return $columnas;
    }

    public function ordenables(): array
    {
        return array_merge(array_keys($this->dimensiones()), ['gastos'], $this->montos());
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);
        $consultas = app()->makeWith(ConsultasGastos::class, ['conexion' => $contexto->conexion]);
        $filas = [];
        foreach ($this->consultar($consultas, $desde, $hasta, ['sucursales' => $contexto->sucursales, 'solo_opex' => (bool) $contexto->parametro('solo_opex', false)]) as $f) {
            $filas[] = $this->mapear($f);
        }
        $orden = $contexto->orden;
        foreach (array_keys($this->dimensiones()) as $d) {
            $orden[] = [$d, 'asc'];
        }
        $montos = array_flip($this->montos());
        usort($filas, function (array $a, array $b) use ($orden, $montos) {
            foreach ($orden as [$c, $dir]) {
                $x = $a[$c] ?? null;
                $y = $b[$c] ?? null;
                $r = match (true) {
                    $x === $y => 0,
                    $x === null => 1,
                    $y === null => -1,
                    isset($montos[$c]) => Decimal::de((string) $x)->compareTo(Decimal::de((string) $y)),
                    is_int($x) && is_int($y) => $x <=> $y,
                    default => strcoll((string) $x, (string) $y),
                };
                if ($r !== 0) {
                    return $dir === 'desc' ? -$r : $r;
                }
            }

            return 0;
        });

        yield from $filas;
    }
}
