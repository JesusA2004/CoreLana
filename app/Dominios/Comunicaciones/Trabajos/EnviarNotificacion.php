<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Trabajos;

use App\Dominios\Comunicaciones\Servicios\ProcesadorEnvios;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Entrega de un envío (cola "notificaciones", después del commit). Los reintentos por
 * error temporal o límite de tasa se hacen con release() y espera creciente; el límite
 * real de intentos con proveedor lo lleva envios_notificacion.intentos.
 */
final class EnviarNotificacion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 60;

    public function __construct(public int $empresaId, public int $envioId)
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

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(ProcesadorEnvios $procesador): void
    {
        $reintentarEn = $procesador->procesar($this->envioId);

        if ($reintentarEn !== null && $this->job !== null) {
            $this->release($reintentarEn);
        }
    }

    public function failed(?Throwable $error): void
    {
        app(ContextoEmpresa::class)->ejecutarEn($this->empresaId, fn () => app(ProcesadorEnvios::class)
            ->marcarFallido($this->envioId, 'Entrega abandonada: '.($error?->getMessage() ?? 'tiempo agotado')));
    }
}
