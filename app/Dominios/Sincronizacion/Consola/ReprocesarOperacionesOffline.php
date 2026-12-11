<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Consola;

use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Servicios\AplicadorOperaciones;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Red de seguridad: reintenta las operaciones que siguen `recibida` (fallo técnico, cola caída) después de N
 * minutos. Programar cada 5 minutos con onOneServer (routes/console.php).
 */
final class ReprocesarOperacionesOffline extends Command
{
    protected $signature = 'corelana:sincronizacion:reprocesar {--minutos=5 : Antigüedad mínima de la recepción} {--limite=500}';

    protected $description = 'Reintenta la aplicación de operaciones offline que siguen recibidas';

    public function handle(ContextoEmpresa $contexto, AplicadorOperaciones $aplicador): int
    {
        $filas = DB::table('operaciones_offline')
            ->where('estado', EstadoOperacionOffline::Recibida->value)
            ->where('recibido_en', '<=', now()->subMinutes(max(0, (int) $this->option('minutos'))))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limite')))
            ->get(['id', 'empresa_id']);

        foreach ($filas->groupBy('empresa_id') as $empresaId => $grupo) {
            $contexto->ejecutarEn((int) $empresaId, fn () => $aplicador->aplicarVarias(array_values($grupo->pluck('id')->map(fn ($v) => (int) $v)->all())));
        }

        $this->info("Operaciones reintentadas: {$filas->count()}");

        return self::SUCCESS;
    }
}
