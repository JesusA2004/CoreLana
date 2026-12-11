<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Contratos\FuenteEmpleadosLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Permisos;

/** «REPORTE DE EMPLEADOS» compatible Lendus (hoja Employees, 9 columnas). Filas: FuenteEmpleadosLendus (Personas). */
final class EmpleadosLendus extends DefinicionLendusBase
{
    public function clave(): string
    {
        return 'empleados_lendus';
    }

    public function nombre(): string
    {
        return 'Empleados (compatible Lendus)';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_EMPLEADOS_LENDUS;
    }

    public function reglas(): array
    {
        return ['sucursales' => ['nullable', 'array', 'max:500'], 'sucursales.*' => ['uuid']];
    }

    public function columnas(): array
    {
        return LayoutsLendus::empleados();
    }

    public function nombreHoja(): string
    {
        return LayoutsLendus::HOJA_EMPLEADOS;
    }

    public function filasTitulo(ContextoReporte $contexto): array
    {
        return [[$this->razonSocial($contexto)], [$this->lineaSucursales($contexto)], ['REPORTE DE EMPLEADOS']];
    }

    public function contar(ContextoReporte $contexto): ?int
    {
        return $this->fuente()->contar($contexto);
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        return $this->fuente()->filas($contexto);
    }

    private function fuente(): FuenteEmpleadosLendus
    {
        return app(FuenteEmpleadosLendus::class);
    }
}
