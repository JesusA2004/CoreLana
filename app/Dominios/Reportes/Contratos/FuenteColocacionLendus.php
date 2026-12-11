<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\FuenteColocacionLendusNula;
use Illuminate\Container\Attributes\Bind;

/**
 * Proveedor de filas de la exportación compatible Lendus — Colocación (B.1): una fila por crédito desembolsado en el rango (desembolsos.fecha_valor), llaves = encabezados de LayoutsLendus::colocacion(). La implementarán Créditos/Desembolsos.
 * Parámetros en $contexto->parametros: desde, hasta (Y-m-d); sucursales en $contexto->sucursales.
 * Debe leer por cursor/lotes de $contexto->db() (réplica), montos como cadena decimal, fechas Y-m-d,
 * catálogos traducidos con EquivalenciasLendus y PII enmascarada si !$contexto->puedeVerPii.
 * Registro (gana sobre #[Bind]):  $this->app->bind(FuenteColocacionLendus::class, MiImplementacion::class);
 */
#[Bind(FuenteColocacionLendusNula::class)]
interface FuenteColocacionLendus
{
    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function filas(ContextoReporte $contexto): iterable;

    public function contar(ContextoReporte $contexto): ?int;
}
