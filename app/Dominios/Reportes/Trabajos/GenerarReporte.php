<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Trabajos;

use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Servicios\MotorReportes;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\MantenerContextoEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Genera un reporte (cola `reportes`, conexión `redis-largos` en producción con retry_after 1900;
 * `database` en Windows local). Sin reintentos automáticos: el estado vive en solicitudes_reporte.
 * Si no hay cupo en el semáforo (por empresa / global), termina sin hacer nada: la solicitud sigue
 * `en_cola` y se despacha cuando se libere un cupo (despacharSiguientes / corelana:reportes:despachar).
 */
final class GenerarReporte implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $empresaId, public readonly int $solicitudId)
    {
        $this->onQueue('reportes');
        $conexion = config('corelana.reportes.conexion_cola');
        if (is_string($conexion) && $conexion !== '') {
            $this->onConnection($conexion);
        }
        $this->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new MantenerContextoEmpresa($this->empresaId)];
    }

    public function handle(ServicioSolicitudesReporte $solicitudes, MotorReportes $motor): void
    {
        if (! $solicitudes->reclamar($this->solicitudId)) {
            return;
        }
        try {
            /** @var SolicitudReporte $solicitud */
            $solicitud = SolicitudReporte::query()->findOrFail($this->solicitudId);
            $motor->generar($solicitud);
        } finally {
            $solicitudes->despacharSiguientes();
        }
    }

    public function failed(?Throwable $e): void
    {
        app(ContextoEmpresa::class)->ejecutarEn($this->empresaId, function () use ($e) {
            app(ServicioSolicitudesReporte::class)->fallar($this->solicitudId, 'El trabajo terminó de forma inesperada'.($e !== null ? ' ('.class_basename($e).')' : '').'.');
        });
    }
}
