<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Trabajos;

use App\Dominios\Sincronizacion\Servicios\AplicadorOperaciones;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Aplica en la cola `sincronizacion` las operaciones de un lote grande. Idempotente: el aplicador solo procesa
 * las que siguen `recibida` (entregas repetidas de la cola no re-aplican).
 */
final class AplicarOperacionesOffline implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<int>  $operaciones
     */
    public function __construct(public int $empresaId, public array $operaciones)
    {
        $this->onQueue('sincronizacion');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(AplicadorOperaciones $aplicador): void
    {
        $aplicador->aplicarVarias($this->operaciones);
    }
}
