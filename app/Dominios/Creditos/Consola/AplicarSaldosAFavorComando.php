<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consola;

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Trabajos\AplicarSaldosAFavor;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:creditos:aplicar-saldo-a-favor — encola, por empresa, la aplicación automática del saldo a
 * favor en la fecha de vencimiento de las cuotas (política de cartera «aplicar_siguiente_vencimiento»).
 * Programación sugerida (routes/console.php, integrador; después del devengo diario):
 *   Schedule::command('corelana:creditos:aplicar-saldo-a-favor')->dailyAt('00:45')->withoutOverlapping()->onOneServer();
 */
final class AplicarSaldosAFavorComando extends Command
{
    protected $signature = 'corelana:creditos:aplicar-saldo-a-favor
        {--empresa= : uuid de una sola empresa}
        {--fecha= : fecha Y-m-d (por omisión hoy en la zona de cada empresa)}';

    protected $description = 'Encola la aplicación automática del saldo a favor a las cuotas que vencen';

    public function handle(ContextoEmpresa $contexto, FechaNegocio $fechas): int
    {
        $uuid = $this->option('empresa');
        $fecha = $this->option('fecha');
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()
            ->when(is_string($uuid) && $uuid !== '', fn ($q) => $q->where('uuid', $uuid))->pluck('id')->all());
        foreach ($ids as $empresaId) {
            $dia = is_string($fecha) && $fecha !== '' ? FechaNegocio::de($fecha)->toDateString() : $contexto->ejecutarEn((int) $empresaId, fn () => $fechas->hoy()->toDateString());
            AplicarSaldosAFavor::dispatch((int) $empresaId, $dia);
            $this->info("Empresa {$empresaId}: aplicación de saldo a favor {$dia} encolada");
        }

        return self::SUCCESS;
    }
}
