<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Cobranza\Servicios\ServicioAlertasCobranza;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:cobranza:resumen-supervisores {empresa} | --todas   (Resumen al supervisor de gestores sin gestiones hoy)
 */
final class ResumenSupervisores extends Command
{
    use PorEmpresa;

    protected $signature = 'corelana:cobranza:resumen-supervisores {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Resumen al supervisor de gestores sin gestiones hoy';

    public function handle(ContextoEmpresa $contexto): int
    {
        return $this->porEmpresa($contexto, function (): string {
            return app(ServicioAlertasCobranza::class)->resumenSinGestiones().' resúmenes generados';
        });
    }
}
