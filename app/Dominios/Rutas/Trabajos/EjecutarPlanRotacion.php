<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Trabajos;

use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Servicios\ServicioRotaciones;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Ejecución asíncrona (cola `operaciones`) de un plan de rotación grande. Idempotente por estado: solo
 * actúa si el plan sigue 'ejecutando'; un fallo deja el plan 'fallido' (sin reintentos: se revalida).
 */
final class EjecutarPlanRotacion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $empresaId, public readonly int $planId)
    {
        $this->onQueue('operaciones');
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioRotaciones $servicio): void
    {
        try {
            $servicio->ejecutar($this->planId);
        } catch (ErrorRutas) {
            // El plan quedó 'fallido' con su error; no se reintenta.
        }
    }
}
