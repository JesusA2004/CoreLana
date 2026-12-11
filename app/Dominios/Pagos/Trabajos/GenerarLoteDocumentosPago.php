<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Trabajos;

use App\Dominios\Pagos\Servicios\ServicioDocumentosPago;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Lote de estados de cuenta / historiales → ZIP (cola 'documentos'). */
final class GenerarLoteDocumentosPago implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 3600;

    public function __construct(public int $empresaId, public int $loteId)
    {
        $this->onQueue((string) config('documentos.cola', 'documentos'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioDocumentosPago $documentos): void
    {
        $documentos->procesarLote($this->loteId);
    }

    public function failed(Throwable $e): void
    {
        app(ContextoEmpresa::class)->ejecutarEn($this->empresaId, fn () => app(ServicioDocumentosPago::class)->marcarLoteFallido($this->loteId, $e->getMessage()));
    }
}
