<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consola;

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Trabajos\DevengarCreditos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:creditos:devengar — encola la corrida diaria (devengo + moratorio + vencidos) por empresa.
 * Programación sugerida (routes/console.php, integrador):
 *   Schedule::command('corelana:creditos:devengar')->dailyAt('00:30')->withoutOverlapping()->onOneServer();
 */
final class DevengarCreditosComando extends Command
{
    protected $signature = 'corelana:creditos:devengar
        {--empresa= : uuid de una sola empresa}
        {--fecha= : fecha de devengo Y-m-d (por omisión hoy en la zona de cada empresa)}
        {--sin-vencidos : no evalúa el traspaso a cartera vencida}';

    protected $description = 'Encola el devengo diario de intereses/moratorios y el traspaso a cartera vencida';

    public function handle(ContextoEmpresa $contexto, FechaNegocio $fechas): int
    {
        $uuid = $this->option('empresa');
        $fecha = $this->option('fecha');
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()
            ->when(is_string($uuid) && $uuid !== '', fn ($q) => $q->where('uuid', $uuid))->pluck('id')->all());
        foreach ($ids as $empresaId) {
            $dia = is_string($fecha) && $fecha !== '' ? FechaNegocio::de($fecha)->toDateString() : $contexto->ejecutarEn((int) $empresaId, fn () => $fechas->hoy()->toDateString());
            DevengarCreditos::dispatch((int) $empresaId, $dia, ! $this->option('sin-vencidos'));
            $this->info("Empresa {$empresaId}: devengo {$dia} encolado");
        }

        return self::SUCCESS;
    }
}
