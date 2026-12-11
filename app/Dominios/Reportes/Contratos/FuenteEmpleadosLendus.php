<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\FuenteEmpleadosLendusNula;
use Illuminate\Container\Attributes\Bind;

/**
 * Proveedor de filas de la exportación compatible Lendus — Employees (B.5): una fila por colaborador, llaves = encabezados de LayoutsLendus::empleados(). La implementará Personas (colaboradores).
 * Parámetros en $contexto->parametros: (sin parámetros); sucursales en $contexto->sucursales.
 * Debe leer por cursor/lotes de $contexto->db() (réplica), montos como cadena decimal, fechas Y-m-d,
 * catálogos traducidos con EquivalenciasLendus y PII enmascarada si !$contexto->puedeVerPii.
 * Registro (gana sobre #[Bind]):  $this->app->bind(FuenteEmpleadosLendus::class, MiImplementacion::class);
 */
#[Bind(FuenteEmpleadosLendusNula::class)]
interface FuenteEmpleadosLendus
{
    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function filas(ContextoReporte $contexto): iterable;

    public function contar(ContextoReporte $contexto): ?int;
}
