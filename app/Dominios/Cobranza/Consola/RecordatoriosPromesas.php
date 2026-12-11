<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:cobranza:recordatorios-promesas {empresa} | --todas   (Programa recordatorios al cliente de promesas próximas a vencer)
 */
final class RecordatoriosPromesas extends Command
{
    use PorEmpresa;

    protected $signature = 'corelana:cobranza:recordatorios-promesas {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Programa recordatorios al cliente de promesas próximas a vencer';

    public function handle(ContextoEmpresa $contexto): int
    {
        return $this->porEmpresa($contexto, function (): string {
            return app(ServicioPromesas::class)->programarRecordatorios().' recordatorios programados';
        });
    }
}
