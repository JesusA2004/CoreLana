<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Permisos;
use Carbon\CarbonImmutable;
use Generator;

/** Costo por sucursal atribuida (directo, prorrateos y gasto corporativo cargado a la sucursal). */
final class CostoPorSucursal extends CostoAtribuidoGastos
{
    public function clave(): string
    {
        return 'costo_por_sucursal';
    }

    public function nombre(): string
    {
        return 'Costo por sucursal';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_COSTO_POR_SUCURSAL;
    }

    protected function dimensiones(): array
    {
        return ['sucursal' => 'Sucursal', 'codigo_sucursal' => 'Código sucursal'];
    }

    protected function montos(): array
    {
        return ['directo', 'prorrateado', 'total', 'opex', 'ebitda', 'alcance_superior'];
    }

    protected function consultar(ConsultasGastos $consultas, CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros): Generator
    {
        return $consultas->costoPorSucursal($desde, $hasta, $filtros);
    }

    protected function mapear(array $fila): array
    {
        return [
            'sucursal' => (string) $fila['sucursal_nombre'], 'codigo_sucursal' => (string) $fila['sucursal_codigo'], 'gastos' => (int) $fila['gastos'],
            'directo' => $fila['directo'], 'prorrateado' => $fila['prorrateado'], 'total' => $fila['total'],
            'opex' => $fila['opex'], 'ebitda' => $fila['ebitda'], 'alcance_superior' => $fila['alcance_superior'] ?? '0.00',
        ];
    }
}
