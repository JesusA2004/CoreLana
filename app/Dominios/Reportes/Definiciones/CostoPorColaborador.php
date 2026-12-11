<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Permisos;
use Carbon\CarbonImmutable;
use Generator;

/** «Cuánto me cuesta este gestor»: gastos atribuidos directamente + su parte de los prorrateos. */
final class CostoPorColaborador extends CostoAtribuidoGastos
{
    public function clave(): string
    {
        return 'costo_por_colaborador';
    }

    public function nombre(): string
    {
        return 'Costo por colaborador';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_COSTO_POR_COLABORADOR;
    }

    protected function dimensiones(): array
    {
        return ['colaborador' => 'Colaborador'];
    }

    protected function consultar(ConsultasGastos $consultas, CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros): Generator
    {
        return $consultas->costoPorColaborador($desde, $hasta, $filtros);
    }

    protected function mapear(array $fila): array
    {
        return [
            'colaborador' => (string) $fila['usuario_nombre'], 'gastos' => (int) $fila['gastos'],
            'directo' => $fila['directo'], 'prorrateado' => $fila['prorrateado'], 'total' => $fila['total'],
            'opex' => $fila['opex'], 'ebitda' => $fila['ebitda'],
        ];
    }
}
