<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Escuchas;

use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * originacion.solicitud_lista_para_desembolso → solicitud de desembolso pendiente con los descuentos del
 * producto. Si Créditos aún no procesó el evento, el crédito se crea aquí (crearDesdeSolicitud es
 * idempotente). Idempotente por evento y por crédito.
 */
final class CrearSolicitudDesdeOriginacion
{
    public function __construct(private readonly ServicioSolicitudesDesembolso $solicitudes) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'originacion.solicitud_lista_para_desembolso' || $evento->empresaId === null) {
            return;
        }
        $solicitud = $evento->carga['solicitud_uuid'] ?? null;
        if (! is_string($solicitud) || $solicitud === '') {
            return;
        }
        ProcesadorIdempotente::unaVez('desembolsos.crear_desde_originacion', $evento->uuid, function () use ($solicitud): void {
            $this->solicitudes->crearDesdeSolicitudCredito($solicitud);
        });
    }
}
