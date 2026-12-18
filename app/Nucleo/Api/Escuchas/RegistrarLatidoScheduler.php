<?php

declare(strict_types=1);

namespace App\Nucleo\Api\Escuchas;

use App\Nucleo\Api\Salud\ControladorSaludApi;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Marca de vida del scheduler: cada tarea programada que arranca actualiza el latido que lee
 * GET /api/v1/salud. Hay tareas cada minuto (outbox, reportes, recordatorios), así que un latido
 * de más de 3 min indica que `schedule:work` no corre en ningún nodo.
 * La caché es compartida (Redis en Linux, database en Windows), por lo que vale con varios nodos.
 */
final class RegistrarLatidoScheduler
{
    public function handle(ScheduledTaskStarting $evento): void
    {
        try {
            Cache::put(ControladorSaludApi::LLAVE_LATIDO_SCHEDULER, CarbonImmutable::now()->toIso8601String(), now()->addDay());
        } catch (Throwable) {
            // La salud nunca debe impedir que corra una tarea programada.
        }
    }
}
