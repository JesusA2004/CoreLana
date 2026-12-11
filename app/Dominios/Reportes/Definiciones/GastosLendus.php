<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\EquivalenciasLendus;

/**
 * «REPORTE DE GASTOS DEL PERIODO» compatible Lendus (hoja `Gastos`, B.4/C.2): filas 1-3 de título,
 * encabezados en la fila 4 con el texto exacto de Lendus y las columnas extra a la derecha.
 * Filas: ConsultasGastos::filasLendus (cursor sobre la conexión de reportes). El «Estatus» admite la
 * equivalencia configurable (catálogo estado_gasto, valor_corelana = estatus Lendus por omisión).
 */
final class GastosLendus extends DefinicionReporteBase
{
    public function clave(): string
    {
        return 'gastos_lendus';
    }

    public function nombre(): string
    {
        return 'Gastos (compatible Lendus)';
    }

    public function descripcion(): string
    {
        return 'Reporte de gastos del periodo con el layout exacto de Lendus (13 columnas + extras).';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_GASTOS_LENDUS;
    }

    public function reglas(): array
    {
        return RangoReporte::reglas();
    }

    public function columnas(): array
    {
        return LayoutsLendus::gastos();
    }

    public function esLayoutFijo(): bool
    {
        return true;
    }

    public function nombreHoja(): string
    {
        return LayoutsLendus::HOJA_GASTOS;
    }

    public function filasTitulo(ContextoReporte $contexto): array
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);
        $titulo = $this->consultas($contexto)->encabezadoLendus($desde, $hasta, $contexto->sucursales);

        return [[$titulo[0]], [$titulo[1]], [$titulo[2]]];
    }

    public function contar(ContextoReporte $contexto): int
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);

        return $contexto->db()->table('gastos')
            ->where('empresa_id', $contexto->empresaId)
            ->whereBetween('fecha_gasto', [$desde->toDateString(), $hasta->toDateString()])
            ->where('estado', '<>', EstadoGasto::Borrador->value)
            ->when($contexto->sucursales !== null, fn ($q) => $q->whereIn('sucursal_id', $contexto->sucursales === [] ? [0] : $contexto->sucursales))
            ->count();
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);
        $equivalencias = new EquivalenciasLendus($contexto);
        foreach ($this->consultas($contexto)->filasLendus($desde, $hasta, $contexto->sucursales) as $fila) {
            $fila['Estatus'] = $equivalencias->traducir('estado_gasto', (string) $fila['Estatus']);

            yield $fila;
        }
    }

    private function consultas(ContextoReporte $contexto): ConsultasGastos
    {
        return app()->makeWith(ConsultasGastos::class, ['conexion' => $contexto->conexion]);
    }
}
