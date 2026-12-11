<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Trabajos;

use App\Dominios\Pagos\Servicios\ServicioImportacionPagos;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Lote de filas de una importación de pagos (cola 'pagos'). Reintentable: cada fila es idempotente
 * (procesada_en + único (importación, fila) en pagos).
 */
final class ProcesarImportacionPagos implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 600;

    /**
     * @param  list<int>  $filaIds
     */
    public function __construct(public int $empresaId, public int $importacionId, public array $filaIds, public ?int $usuarioId)
    {
        $this->onQueue('pagos');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioImportacionPagos $servicio): void
    {
        $usuario = $this->usuarioId !== null ? User::query()->find($this->usuarioId) : null;
        $servicio->procesarLote($this->importacionId, $this->filaIds, $usuario);
    }

    public function failed(Throwable $e): void
    {
        app(ContextoEmpresa::class)->ejecutarEn($this->empresaId, fn () => app(ServicioImportacionPagos::class)->marcarFallida($this->importacionId, $e->getMessage()));
    }
}
