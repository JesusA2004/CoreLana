<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Trabajos;

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aplicación automática del saldo a favor (cola «devengos») de una empresa a la fecha: créditos con
 * política «aplicar al siguiente vencimiento» y una cuota exigible. Una transacción por crédito; es
 * idempotente (origen = crédito + fecha), así que re-ejecutar el mismo día no aplica dos veces.
 */
final class AplicarSaldosAFavor implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public function __construct(public int $empresaId, public string $fecha)
    {
        $this->onQueue('devengos');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return "creditos-saldo-a-favor-{$this->empresaId}-{$this->fecha}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioCredito $servicio): void
    {
        $fecha = FechaNegocio::de($this->fecha);
        foreach ($servicio->candidatosSaldoAFavor($fecha) as $uuid) {
            try {
                $servicio->aplicarSaldoAFavor($uuid, $fecha);
            } catch (Throwable $e) {
                Log::error('creditos.saldo_a_favor_fallido', ['empresa_id' => $this->empresaId, 'credito_uuid' => $uuid, 'fecha' => $this->fecha, 'error' => $e->getMessage()]);
            }
        }
    }
}
