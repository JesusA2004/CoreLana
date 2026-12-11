<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Escuchas;

use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * rutas.rotacion_ejecutada (cartera_sigue_a = "ruta") → el titular de los créditos de cada ruta
 * rotada pasa al gestor entrante (movimientos[{orden, ruta_uuid, gestor_entrante_uuid, ...}]).
 */
final class AplicarRotacionRutas
{
    public function __construct(private readonly ServicioCartera $cartera) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'rutas.rotacion_ejecutada' || $evento->empresaId === null) {
            return;
        }
        $c = $evento->carga;
        if (($c['cartera_sigue_a'] ?? 'ruta') !== 'ruta' || ! is_array($c['movimientos'] ?? null)) {
            return;
        }
        /** @var list<array<string, mixed>> $movimientos */
        $movimientos = array_values(array_filter($c['movimientos'], 'is_array'));
        $plan = is_string($c['plan_uuid'] ?? null) ? $c['plan_uuid'] : $evento->uuid;
        $folio = is_string($c['folio'] ?? null) ? $c['folio'] : null;
        ProcesadorIdempotente::unaVez('creditos.rotacion_rutas', $evento->uuid, function () use ($plan, $movimientos, $folio): void {
            $this->cartera->aplicarRotacion($plan, $movimientos, $folio);
        });
    }
}
