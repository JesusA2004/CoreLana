<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos;

use App\Dominios\Desembolsos\Servicios\FuenteColocacionDesembolsos;
use App\Dominios\Reportes\Contratos\FuenteColocacionLendus;
use Illuminate\Support\ServiceProvider;

/**
 * Registro del dominio Desembolsos en los contratos de otros dominios (agregar a bootstrap/providers.php):
 *  - Reportes: exportación compatible Lendus de Colocación.
 * La fuente conciliable de Tesorería y la fuente de corte (Reportes\FuenteCorteDesembolsos) se etiquetan en
 * AppServiceProvider (sentencias propias).
 * El ProveedorDispersion usa por omisión el simulador (#[Bind]); un adaptador real se enlaza aquí.
 */
final class ProveedorDesembolsos extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FuenteColocacionLendus::class, FuenteColocacionDesembolsos::class);
    }
}
