<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Consola;

use App\Dominios\Caja\Servicios\ServicioEntregasEfectivo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:caja:alertar-entregas   (programar cada 5 min; todas las empresas, cada una en su contexto)
 * Emite caja.entrega_pendiente para entregas sin recibir más de N minutos (configuración por empresa).
 */
final class AlertarEntregasPendientes extends Command
{
    protected $signature = 'corelana:caja:alertar-entregas {--minutos= : Sobrescribe la configuración de la empresa}';

    protected $description = 'Alerta entregas de efectivo pendientes de recepción por la coordinadora';

    public function handle(ServicioEntregasEfectivo $entregas, ContextoEmpresa $contexto): int
    {
        $minutos = $this->option('minutos') !== null ? max(1, (int) $this->option('minutos')) : null;
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()->pluck('id')->all());
        foreach ($ids as $empresaId) {
            $n = $contexto->ejecutarEn((int) $empresaId, fn () => $entregas->alertarPendientes($minutos));
            if ($n > 0) {
                $this->info("Empresa {$empresaId}: {$n} entregas pendientes alertadas");
            }
        }

        return self::SUCCESS;
    }
}
