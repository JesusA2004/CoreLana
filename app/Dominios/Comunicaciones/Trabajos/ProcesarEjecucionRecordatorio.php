<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Trabajos;

use App\Dominios\Comunicaciones\Servicios\MotorRecordatorios;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Procesa una corrida reclamada de una programación (cola "notificaciones").
 * Reprocesar es seguro: cada notificación tiene clave de idempotencia por cuota y fecha.
 */
final class ProcesarEjecucionRecordatorio implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $empresaId, public int $ejecucionId)
    {
        $this->onQueue('notificaciones');
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(MotorRecordatorios $motor): void
    {
        $motor->ejecutar($this->ejecucionId);
    }
}
