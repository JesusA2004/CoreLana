<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Trabajos;

use App\Dominios\Pagos\Servicios\ServicioRecibos;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * PDF del recibo oficial en la cola 'documentos'. Idempotente: si el recibo ya tiene PDF no hace nada.
 */
final class GenerarPdfRecibo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public int $timeout = 180;

    public function __construct(public int $empresaId, public int $reciboId)
    {
        $this->onQueue((string) config('documentos.cola', 'documentos'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioRecibos $recibos): void
    {
        $recibos->generarPdf($this->reciboId);
    }
}
