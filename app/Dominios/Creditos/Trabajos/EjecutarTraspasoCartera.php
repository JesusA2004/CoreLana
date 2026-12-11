<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Trabajos;

use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Ejecuta un traspaso de cartera autorizado en lotes (cola «operaciones»). Cada lote es una
 * transacción; el avance (procesados/omitidos) es visible en GET /traspasos/{uuid}. Reintentable:
 * los detalles ya procesados no se vuelven a tocar.
 */
final class EjecutarTraspasoCartera implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 900;

    public int $tries = 3;

    public function __construct(public int $empresaId, public int $traspasoId, public int $tamanoLote = ServicioCartera::TAMANO_LOTE)
    {
        $this->onQueue('operaciones');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return "creditos-traspaso-{$this->empresaId}-{$this->traspasoId}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioCartera $cartera): void
    {
        do {
            $restantes = $cartera->procesarLote($this->traspasoId, $this->tamanoLote);
        } while ($restantes > 0);
    }

    public function failed(?Throwable $error): void
    {
        app(ContextoEmpresa::class)->ejecutarEn($this->empresaId, fn () => app(ServicioCartera::class)
            ->marcarFallido($this->traspasoId, $error?->getMessage() ?? 'Error desconocido'));
    }
}
