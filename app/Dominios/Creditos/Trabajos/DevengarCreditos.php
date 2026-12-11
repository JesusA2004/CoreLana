<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Trabajos;

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Corrida diaria de una empresa (cola «devengos»): devengo de interés + moratorio y, con
 * $marcarVencidos, traspaso a cartera vencida. Una transacción por crédito (un error en un crédito
 * no detiene la corrida; se reporta y se reintenta en la siguiente: el devengo es idempotente).
 */
final class DevengarCreditos implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public function __construct(public int $empresaId, public string $fecha, public bool $marcarVencidos = true)
    {
        $this->onQueue('devengos');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return "creditos-devengo-{$this->empresaId}-{$this->fecha}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioDevengo $servicio): void
    {
        $fecha = FechaNegocio::de($this->fecha);
        foreach ($servicio->activos() as $creditoId) {
            try {
                $servicio->devengarCredito($creditoId, $fecha);
                if ($this->marcarVencidos) {
                    $servicio->evaluarCartera($creditoId, $fecha);
                }
            } catch (Throwable $e) {
                Log::error('creditos.devengo_fallido', ['empresa_id' => $this->empresaId, 'credito_id' => $creditoId, 'fecha' => $this->fecha, 'error' => $e->getMessage()]);
            }
        }
    }
}
