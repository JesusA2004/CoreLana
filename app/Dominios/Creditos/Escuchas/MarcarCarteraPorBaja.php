<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Escuchas;

use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * personas.colaborador_dado_de_baja / seguridad.usuario_dado_de_baja → la cartera (titular/volante) del usuario queda pendiente de
 * traspaso (GET /api/v1/creditos/cartera/pendiente-traspaso). No reasigna automáticamente: el traspaso
 * lo crea y autoriza un responsable.
 */
final class MarcarCarteraPorBaja
{
    public function __construct(private readonly ServicioCartera $cartera) {}

    public function handle(EventoOutbox $evento): void
    {
        if (! in_array($evento->tipo, ['personas.colaborador_dado_de_baja', 'seguridad.usuario_dado_de_baja'], true) || $evento->empresaId === null) {
            return;
        }
        $usuarioId = $evento->carga['usuario_id'] ?? null;
        if (! is_int($usuarioId) && ! (is_string($usuarioId) && ctype_digit($usuarioId))) {
            return;
        }
        $fecha = is_string($evento->carga['fecha_baja'] ?? null) ? $evento->carga['fecha_baja'] : '';
        $motivo = trim(($evento->tipo === 'seguridad.usuario_dado_de_baja' ? 'Baja de usuario ' : 'Baja de colaborador ').$fecha);
        ProcesadorIdempotente::unaVez('creditos.cartera_por_baja', $evento->uuid, function () use ($usuarioId, $motivo): void {
            $this->cartera->marcarPendientePorBaja((int) $usuarioId, $motivo);
        });
    }
}
