<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Trabajos;

use App\Dominios\Migracion\Servicios\ServicioLotesMigracion;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Ejecuta una etapa de un lote de migración (cargar, validar, simular, aplicar) en la cola
 * «operaciones». Una sola etapa por lote a la vez (ShouldBeUnique + etapa_en_curso). Las fallas
 * quedan en el lote; aplicar es reanudable (las filas aplicadas no se repiten).
 */
final class ProcesarLoteMigracion implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $empresaId, public int $loteId, public string $etapa, public int $usuarioId)
    {
        $this->onQueue('operaciones');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return "migracion-lote-{$this->empresaId}-{$this->loteId}";
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioLotesMigracion $servicio): void
    {
        $servicio->ejecutarEtapa($this->loteId, $this->etapa, $this->usuarioId);
    }
}
