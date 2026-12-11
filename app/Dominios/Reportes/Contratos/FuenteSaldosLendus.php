<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\FuenteSaldosLendusSnapshot;
use Illuminate\Container\Attributes\Bind;

/**
 * Proveedor de filas del Analítico de saldos compatible Lendus (B.3, 156 columnas): una fila por
 * crédito en la fecha de corte, llaves = claves de LayoutsLendus::saldos() (columnas de snapshots_cartera).
 * Por omisión lee snapshots_cartera del corte CERRADO indicado (reproducible). Créditos puede registrar
 * otra implementación (p. ej. foto diaria de una fecha sin corte) con
 *   $this->app->bind(FuenteSaldosLendus::class, MiImplementacion::class);
 * Parámetros: corte (uuid de un corte de cartera cerrado).
 */
#[Bind(FuenteSaldosLendusSnapshot::class)]
interface FuenteSaldosLendus
{
    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function filas(ContextoReporte $contexto): iterable;

    public function contar(ContextoReporte $contexto): ?int;
}
