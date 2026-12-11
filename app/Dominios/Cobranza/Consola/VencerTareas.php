<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Cobranza\Servicios\ServicioTareasVolante;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:cobranza:vencer-tareas {empresa} | --todas   (Vence tareas temporales de volantes cuya vigencia o cobertura terminó)
 */
final class VencerTareas extends Command
{
    use PorEmpresa;

    protected $signature = 'corelana:cobranza:vencer-tareas {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Vence tareas temporales de volantes cuya vigencia o cobertura terminó';

    public function handle(ContextoEmpresa $contexto): int
    {
        return $this->porEmpresa($contexto, function (): string {
            return app(ServicioTareasVolante::class)->vencer().' tareas vencidas';
        });
    }
}
