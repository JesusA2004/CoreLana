<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Consola;

use App\Dominios\Comunicaciones\Trabajos\EnviarNotificacion;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Red de seguridad: re-encola envíos pendientes ya vencidos cuyo job se perdió
 * (caída del worker, cola vaciada). El job es idempotente (reclamo condicional).
 */
final class DespacharEnviosPendientes extends Command
{
    protected $signature = 'corelana:notificaciones:despachar-pendientes {--minutos=10 : antigüedad mínima sin movimiento}';

    protected $description = 'Re-encola envíos de notificación pendientes atascados';

    public function handle(): int
    {
        $ahora = CarbonImmutable::now();
        $limite = $ahora->subMinutes(max(1, (int) $this->option('minutos')));
        $total = 0;

        DB::table('envios_notificacion')
            ->where('estado', 'pendiente')
            ->where(fn ($q) => $q->whereNull('programado_para')->orWhere('programado_para', '<=', $ahora))
            ->where(fn ($q) => $q->whereNull('bloqueado_hasta')->orWhere('bloqueado_hasta', '<', $ahora))
            ->where('updated_at', '<', $limite)
            ->orderBy('id')
            ->select(['id', 'empresa_id'])
            ->chunkById(500, function ($filas) use (&$total, $ahora): void {
                foreach ($filas as $fila) {
                    DB::table('envios_notificacion')->where('id', $fila->id)->update(['updated_at' => $ahora]);
                    EnviarNotificacion::dispatch((int) $fila->empresa_id, (int) $fila->id);
                    $total++;
                }
            });

        $this->info("Envíos re-encolados: {$total}");

        return self::SUCCESS;
    }
}
