<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Consola;

use App\Dominios\Rutas\Servicios\ConfiguracionRutas;
use App\Dominios\Rutas\Servicios\ParticionesRastreo;
use Illuminate\Console\Command;

/**
 * Crea las particiones mensuales futuras de puntos_rastreo y, con --depurar, aplica la retención.
 * Programado a diario (onOneServer) en routes/console.php.
 */
final class ParticionesPuntosRastreo extends Command
{
    protected $signature = 'corelana:rutas:particiones
        {--meses=3 : Meses futuros a crear además del actual}
        {--depurar : Elimina particiones más antiguas que la retención}
        {--retencion= : Meses de retención (por defecto rutas.retencion.meses_puntos = 6)}';

    protected $description = 'Crea particiones mensuales de puntos_rastreo y aplica la política de retención';

    public function handle(ParticionesRastreo $particiones): int
    {
        foreach ($particiones->crear(max(0, (int) $this->option('meses'))) as $nombre) {
            $this->info("Partición creada: {$nombre}");
        }

        if ($this->option('depurar')) {
            $retencion = (int) ($this->option('retencion') ?: ConfiguracionRutas::DEFECTOS['rutas.retencion.meses_puntos']);

            foreach ($particiones->depurar($retencion) as $nombre) {
                $this->info("Partición eliminada por retención: {$nombre}");
            }

            $borradas = $particiones->depurarUltimasPosiciones((int) ConfiguracionRutas::DEFECTOS['rutas.retencion.dias_ultima_posicion']);
            $this->info("Últimas posiciones depuradas: {$borradas}");
        }

        return self::SUCCESS;
    }
}
