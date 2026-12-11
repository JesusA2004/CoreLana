<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Cobranza\Servicios\ServicioAlertasCobranza;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:cobranza:alertas-mora {empresa} | --todas   (Alerta créditos que entran a tramos de mora (>30/60/90 días, configurable))
 */
final class AlertasMora extends Command
{
    use PorEmpresa;

    protected $signature = 'corelana:cobranza:alertas-mora {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Alerta créditos que entran a tramos de mora (>30/60/90 días, configurable)';

    public function handle(ContextoEmpresa $contexto): int
    {
        return $this->porEmpresa($contexto, function (): string {
            return app(ServicioAlertasCobranza::class)->alertarTramosMora().' alertas de tramo nuevas';
        });
    }
}
