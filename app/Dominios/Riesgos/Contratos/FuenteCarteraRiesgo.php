<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Contratos;

use App\Dominios\Riesgos\Datos\ExposicionPersona;
use App\Dominios\Riesgos\Servicios\FuenteCarteraRiesgoNula;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto hacia Créditos: exposición vigente por persona para las alertas tempranas
 * (concentración, atraso creciente, múltiples créditos).
 *
 * Implementación por defecto: FuenteCarteraRiesgoNula (sin cartera) hasta que Créditos registre
 * la suya con $app->bind(FuenteCarteraRiesgo::class, ...), que tiene prioridad sobre #[Bind].
 */
#[Bind(FuenteCarteraRiesgoNula::class)]
interface FuenteCarteraRiesgo
{
    /**
     * Personas con al menos un crédito activo en la empresa en contexto.
     *
     * @return iterable<ExposicionPersona>
     */
    public function exposiciones(): iterable;
}
