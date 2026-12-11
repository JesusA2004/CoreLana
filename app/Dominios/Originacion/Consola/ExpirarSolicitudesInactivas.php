<?php

namespace App\Dominios\Originacion\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Originacion\Acciones\ExpirarSolicitudes;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:originacion:expirar --dias=60   (todas las empresas; cada una en su contexto)
 */
final class ExpirarSolicitudesInactivas extends Command
{
    protected $signature = 'corelana:originacion:expirar {--dias=60 : Días sin cambio de estado}';

    protected $description = 'Expira solicitudes de crédito no finales sin movimiento';

    public function handle(ExpirarSolicitudes $accion, ContextoEmpresa $contexto): int
    {
        $dias = max(1, (int) $this->option('dias'));
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()->pluck('id')->all());
        foreach ($ids as $empresaId) {
            $n = $contexto->ejecutarEn((int) $empresaId, fn () => $accion->ejecutar($dias));
            $this->info("Empresa {$empresaId}: {$n} solicitudes expiradas");
        }

        return self::SUCCESS;
    }
}
