<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Consola;

use App\Dominios\Gastos\Servicios\ServicioGastosRecurrentes;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * corelana:gastos:generar-recurrentes — genera los borradores de gastos recurrentes vencidos
 * de todas las empresas (cada una en su contexto). Idempotente por (plantilla, periodo).
 *
 * Programación (routes/console.php, a cargo del integrador):
 *   Schedule::command('corelana:gastos:generar-recurrentes')->dailyAt('05:00')->withoutOverlapping()->onOneServer();
 */
final class GenerarGastosRecurrentes extends Command
{
    protected $signature = 'corelana:gastos:generar-recurrentes
        {--empresa= : uuid de una sola empresa}
        {--fecha= : fecha de corte Y-m-d (por omisión hoy en la zona de cada empresa)}';

    protected $description = 'Genera los borradores de gastos recurrentes (renta, servicios…) vencidos';

    public function handle(ServicioGastosRecurrentes $servicio, ContextoEmpresa $contexto): int
    {
        $uuid = $this->option('empresa');
        $fecha = $this->option('fecha');
        $conFecha = is_string($fecha) && $fecha !== '';
        $hoy = $conFecha ? CarbonImmutable::createFromFormat('!Y-m-d', $fecha) : null;
        if ($conFecha && $hoy === null) {
            $this->error('Fecha inválida (use Y-m-d).');

            return self::FAILURE;
        }

        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()
            ->when(is_string($uuid) && $uuid !== '', fn ($q) => $q->where('uuid', $uuid))
            ->pluck('id')->all());

        $total = 0;
        foreach ($ids as $empresaId) {
            $creados = $contexto->ejecutarEn((int) $empresaId, fn () => $servicio->generar($hoy));
            $total += count($creados);
            if ($creados !== []) {
                $this->info("Empresa {$empresaId}: ".count($creados).' borradores generados');
            }
        }
        $this->info("Total: {$total}");

        return self::SUCCESS;
    }
}
