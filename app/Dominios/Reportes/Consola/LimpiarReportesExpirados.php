<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Consola;

use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use Illuminate\Console\Command;

/**
 * Elimina los archivos de reportes vencidos (expira_en) y marca las solicitudes como expiradas.
 *   Schedule::command('corelana:reportes:limpiar-expirados')->hourly()->onOneServer();
 */
final class LimpiarReportesExpirados extends Command
{
    protected $signature = 'corelana:reportes:limpiar-expirados';

    protected $description = 'Borra archivos de reportes vencidos';

    public function handle(ServicioSolicitudesReporte $servicio): int
    {
        $this->info('Reportes expirados: '.$servicio->limpiarExpirados());

        return self::SUCCESS;
    }
}
