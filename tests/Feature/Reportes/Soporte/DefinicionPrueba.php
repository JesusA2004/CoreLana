<?php

declare(strict_types=1);

namespace Tests\Feature\Reportes\Soporte;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Definiciones\DefinicionReporteBase;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Permisos;

/**
 * Reporte sintético para pruebas del motor: N filas de generate_series leídas en streaming de la
 * conexión de reportes. sucursal = S{n % 3}, caja = C{n % 2}, monto = n × 1.10 (exacto en NUMERIC),
 * concepto con una fórmula maliciosa en la fila 1.
 */
final class DefinicionPrueba extends DefinicionReporteBase
{
    private const ORDEN = ['n' => 'n', 'sucursal' => 'sucursal', 'caja' => 'caja', 'monto' => 'monto'];

    public function clave(): string
    {
        return 'prueba_series';
    }

    public function nombre(): string
    {
        return 'Prueba series';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_GASTOS_DETALLADO;
    }

    public function reglas(): array
    {
        return ['filas' => ['required', 'integer', 'between:0,100000']];
    }

    public function columnas(): array
    {
        return [
            new Columna('n', 'Número', T::Entero, false),
            new Columna('sucursal', 'Sucursal'),
            new Columna('caja', 'Caja'),
            new Columna('concepto', 'Concepto'),
            new Columna('monto', 'Monto', T::Monto),
            new Columna('fecha', 'Fecha', T::Fecha),
        ];
    }

    public function ordenables(): array
    {
        return array_keys(self::ORDEN);
    }

    public function disenoPredeterminado(): array
    {
        return ['columnas' => ['n', 'sucursal', 'caja', 'concepto', 'monto', 'fecha'], 'orden' => [['n', 'asc']]];
    }

    public function contar(ContextoReporte $contexto): int
    {
        return (int) $contexto->parametro('filas');
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $n = (int) $contexto->parametro('filas');
        $q = $contexto->db()->query()->fromRaw('generate_series(1, ?) AS n', [$n])
            ->selectRaw("n, 'S' || (n % 3) AS sucursal, 'C' || (n % 2) AS caja, (n * 1.10)::numeric(24,2)::text AS monto, CASE WHEN n = 1 THEN '=HYPERLINK(\"http://x\")' ELSE 'Concepto ' || n END AS concepto, DATE '2026-12-01' AS fecha");
        foreach ($this->cursorServidor($contexto->db(), $this->ordenar($q, $contexto, self::ORDEN, 'n')) as $f) {
            yield ['n' => (int) $f['n'], 'sucursal' => $f['sucursal'], 'caja' => $f['caja'], 'concepto' => $f['concepto'], 'monto' => $f['monto'], 'fecha' => substr((string) $f['fecha'], 0, 10)];
        }
    }
}
