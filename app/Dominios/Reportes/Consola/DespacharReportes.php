<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Consola;

use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use Illuminate\Console\Command;

/**
 * Respaldo del despacho de reportes: recupera trabajos huérfanos (latido vencido) y despacha las
 * solicitudes en cola mientras haya cupo. Programación sugerida:
 *   Schedule::command('corelana:reportes:despachar')->everyMinute()->withoutOverlapping()->onOneServer();
 */
final class DespacharReportes extends Command
{
    protected $signature = 'corelana:reportes:despachar';

    protected $description = 'Recupera reportes huérfanos y despacha los que esperan cupo';

    public function handle(ServicioSolicitudesReporte $servicio): int
    {
        $huerfanos = $servicio->recuperarHuerfanos();
        $despachados = $servicio->despacharSiguientes();
        $this->info("Huérfanos recuperados: {$huerfanos}; despachados: {$despachados}");

        return self::SUCCESS;
    }
}
