<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Consola;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea las particiones mensuales futuras de snapshots_cartera.
 *   Schedule::command('corelana:reportes:particiones --meses=3')->monthlyOn(1, '01:00')->onOneServer();
 */
final class CrearParticionesSnapshots extends Command
{
    protected $signature = 'corelana:reportes:particiones {--meses=3}';

    protected $description = 'Crea particiones mensuales futuras de snapshots_cartera';

    public function handle(): int
    {
        $inicio = CarbonImmutable::now()->startOfMonth();
        for ($i = 0; $i <= max(0, (int) $this->option('meses')); $i++) {
            $nombre = DB::selectOne('SELECT reportes_crear_particion_snapshots(?::date) AS n', [$inicio->addMonths($i)->toDateString()]);
            $this->line((string) ($nombre->n ?? ''));
        }

        return self::SUCCESS;
    }
}
