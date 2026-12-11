<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\DisenoReporte;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Generator;

/**
 * Convierte el flujo de filas (ya ordenado por las columnas de agrupación) en eventos para los
 * escritores, en streaming y con memoria constante:
 *   ['tipo' => 'grupo',    'nivel' => n, 'etiqueta' => 'Sucursal: Centro']
 *   ['tipo' => 'fila',     'valores' => [...]]
 *   ['tipo' => 'subtotal', 'nivel' => n, 'etiqueta' => 'Subtotal Sucursal: Centro', 'conteo' => k, 'valores' => [clave => '0.00']]
 *   ['tipo' => 'total',    'etiqueta' => 'Total general', 'conteo' => k, 'valores' => [...]]
 * Las sumas de las columnas totalizables se hacen con BigDecimal (exactas) y se entregan como cadena.
 */
final class ProcesadorFilas
{
    /**
     * @param  iterable<int, array<string, mixed>>  $filas
     * @return Generator<int, array<string, mixed>>
     */
    public function procesar(iterable $filas, DisenoReporte $diseno): Generator
    {
        $totalizables = array_values(array_filter($diseno->columnas, fn (Columna $c) => $c->totalizable));
        $niveles = $diseno->agrupar;
        $n = count($niveles);
        $actuales = null;
        /** @var array<int, array{sumas: array<string, BigDecimal>, conteo: int}> $acumulados */
        $acumulados = [];
        $general = $this->vacio($totalizables);

        foreach ($filas as $fila) {
            $valoresGrupo = array_map(fn (string $g) => self::textoGrupo($fila[$g] ?? null), $niveles);

            $desde = null;
            if ($actuales === null) {
                $desde = 0;
            } else {
                for ($k = 0; $k < $n; $k++) {
                    if ($valoresGrupo[$k] !== $actuales[$k]) {
                        $desde = $k;
                        break;
                    }
                }
                if ($desde !== null) {
                    yield from $this->cerrarNiveles($desde, $n, $niveles, $actuales, $acumulados, $diseno);
                }
            }
            if ($desde !== null) {
                for ($k = $desde; $k < $n; $k++) {
                    $acumulados[$k] = $this->vacio($totalizables);
                    yield ['tipo' => 'grupo', 'nivel' => $k, 'etiqueta' => ($diseno->etiquetasGrupo[$niveles[$k]] ?? $niveles[$k]).': '.$valoresGrupo[$k]];
                }
            }
            $actuales = $valoresGrupo;

            for ($k = 0; $k < $n; $k++) {
                $acumulados[$k] = $this->acumular($acumulados[$k], $totalizables, $fila);
            }
            $general = $this->acumular($general, $totalizables, $fila);

            yield ['tipo' => 'fila', 'valores' => $fila];
        }

        if ($actuales !== null) {
            yield from $this->cerrarNiveles(0, $n, $niveles, $actuales, $acumulados, $diseno);
        }
        if ($diseno->totales && $totalizables !== []) {
            yield ['tipo' => 'total', 'etiqueta' => 'Total general', 'conteo' => $general['conteo'], 'valores' => $this->textos($general['sumas'])];
        }
    }

    /**
     * @param  array{sumas: array<string, BigDecimal>, conteo: int}  $acumulado
     * @param  list<Columna>  $totalizables
     * @param  array<string, mixed>  $fila
     * @return array{sumas: array<string, BigDecimal>, conteo: int}
     */
    private function acumular(array $acumulado, array $totalizables, array $fila): array
    {
        foreach ($totalizables as $c) {
            $acumulado['sumas'][$c->clave] = ($acumulado['sumas'][$c->clave] ?? Decimal::cero())->plus(Decimal::de(self::numero($fila[$c->clave] ?? null)));
        }

        return ['sumas' => $acumulado['sumas'], 'conteo' => $acumulado['conteo'] + 1];
    }

    /**
     * @param  list<string>  $niveles
     * @param  list<string>  $actuales
     * @param  array<int, array{sumas: array<string, BigDecimal>, conteo: int}>  $acumulados
     * @return Generator<int, array<string, mixed>>
     */
    private function cerrarNiveles(int $desde, int $n, array $niveles, array $actuales, array $acumulados, DisenoReporte $diseno): Generator
    {
        for ($k = $n - 1; $k >= $desde; $k--) {
            yield [
                'tipo' => 'subtotal',
                'nivel' => $k,
                'etiqueta' => 'Subtotal '.($diseno->etiquetasGrupo[$niveles[$k]] ?? $niveles[$k]).': '.$actuales[$k],
                'conteo' => $acumulados[$k]['conteo'],
                'valores' => $this->textos($acumulados[$k]['sumas']),
            ];
        }
    }

    /**
     * @param  list<Columna>  $totalizables
     * @return array{sumas: array<string, BigDecimal>, conteo: int}
     */
    private function vacio(array $totalizables): array
    {
        $sumas = [];
        foreach ($totalizables as $c) {
            $sumas[$c->clave] = BigDecimal::zero();
        }

        return ['sumas' => $sumas, 'conteo' => 0];
    }

    /**
     * @param  array<string, BigDecimal>  $sumas
     * @return array<string, string>
     */
    private function textos(array $sumas): array
    {
        return array_map(fn (BigDecimal $v) => Decimal::texto($v), $sumas);
    }

    private static function textoGrupo(mixed $valor): string
    {
        return $valor === null || $valor === '' ? '(sin dato)' : (is_scalar($valor) ? (string) $valor : '');
    }

    private static function numero(mixed $valor): string
    {
        if (is_int($valor)) {
            return (string) $valor;
        }

        return is_string($valor) && preg_match('/^-?\d+(\.\d+)?$/', $valor) ? $valor : '0';
    }
}
