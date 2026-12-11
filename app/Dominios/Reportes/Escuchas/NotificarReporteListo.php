<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escuchas;

use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Reportes\Servicios\RegistroReportes;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * reportes.reporte_completado → «Tu reporte está listo» por bandeja in-app y push al solicitante
 * (Comunicaciones, categoría cuenta). Una sola vez por evento (ProcesadorIdempotente); un fallo de
 * notificación nunca afecta al reporte.
 */
final class NotificarReporteListo
{
    public function __construct(private readonly ServicioNotificaciones $notificaciones, private readonly RegistroReportes $registro) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'reportes.reporte_completado' || $evento->empresaId === null) {
            return;
        }
        $c = $evento->carga;
        $usuarioId = $c['usuario_id'] ?? null;
        $uuid = $c['solicitud_uuid'] ?? null;
        if (! is_int($usuarioId) || ! is_string($uuid)) {
            return;
        }

        ProcesadorIdempotente::unaVez('reportes.NotificarReporteListo', $evento->uuid, function () use ($usuarioId, $uuid, $c) {
            try {
                $nombre = $this->registro->obtener((string) ($c['tipo_reporte'] ?? ''))->nombre();
            } catch (Throwable) {
                $nombre = 'solicitado';
            }
            try {
                $this->notificaciones->notificar(
                    DestinatarioNotificacion::usuario($usuarioId),
                    new ContenidoNotificacion('Tu reporte está listo', "El reporte «{$nombre}» ya puede descargarse.", CategoriaNotificacion::Cuenta),
                    [],
                    [CanalNotificacion::InApp, CanalNotificacion::Push],
                    'reportes.reporte_completado:'.$uuid,
                    PrioridadNotificacion::Normal,
                    ['pantalla' => 'reporte', 'reporte_uuid' => $uuid],
                    origen: 'evento:reportes.reporte_completado',
                );
            } catch (Throwable $e) {
                Log::warning('reportes.notificacion_fallida', ['solicitud' => $uuid, 'error' => $e->getMessage()]);
            }
        });
    }
}
