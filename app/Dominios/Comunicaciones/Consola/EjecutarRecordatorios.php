<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Consola;

use App\Dominios\Comunicaciones\Servicios\MotorRecordatorios;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Programar cada minuto con onOneServer() (routes/console.php). Aun sin onOneServer la
 * unicidad de ejecuciones_recordatorio impide corridas duplicadas.
 */
final class EjecutarRecordatorios extends Command
{
    protected $signature = 'corelana:recordatorios:ejecutar {--empresa= : id interno de una sola empresa}';

    protected $description = 'Evalúa las programaciones de recordatorio vencidas (zona horaria de cada empresa) y encola sus corridas';

    public function handle(MotorRecordatorios $motor): int
    {
        $empresa = $this->option('empresa');
        $reclamadas = $motor->evaluar(CarbonImmutable::now(), is_numeric($empresa) ? (int) $empresa : null);

        if ($reclamadas > 0) {
            $this->info("Corridas de recordatorio encoladas: {$reclamadas}");
        }

        return self::SUCCESS;
    }
}
