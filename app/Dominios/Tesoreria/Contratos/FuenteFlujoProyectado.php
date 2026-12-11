<?php

namespace App\Dominios\Tesoreria\Contratos;

use App\Dominios\Tesoreria\Datos\FlujoProyectado;
use Carbon\CarbonImmutable;

/**
 * Fuente de flujos de efectivo programados para la proyección de tesorería.
 *
 * Desembolsos (salidas programadas) y Pagos/Créditos (cobranza esperada por calendario) deben
 * implementarla y etiquetarla:
 *   $this->app->tag([DesembolsosProgramados::class], FuenteFlujoProyectado::ETIQUETA);
 * Sin fuentes registradas la proyección solo contiene los traslados de tesorería (nunca cifras inventadas).
 */
interface FuenteFlujoProyectado
{
    public const ETIQUETA = 'tesoreria.fuentes_flujo';

    public function nombre(): string;

    /**
     * @return iterable<FlujoProyectado>
     */
    public function proyectar(CarbonImmutable $desde, CarbonImmutable $hasta, string $moneda): iterable;
}
