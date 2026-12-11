<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Escuchas;

use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * originacion.solicitud_lista_para_desembolso → crédito en pendiente_desembolso (idempotente por
 * solicitud y por evento).
 */
final class CrearCreditoDesdeOriginacion
{
    public function __construct(private readonly ServicioCredito $creditos) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'originacion.solicitud_lista_para_desembolso' || $evento->empresaId === null) {
            return;
        }
        $solicitud = $evento->carga['solicitud_uuid'] ?? null;
        if (! is_string($solicitud) || $solicitud === '') {
            return;
        }
        ProcesadorIdempotente::unaVez('creditos.crear_desde_originacion', $evento->uuid, function () use ($solicitud): void {
            $this->creditos->crearDesdeSolicitud($solicitud);
        });
    }
}
