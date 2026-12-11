<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Escuchas;

use App\Dominios\Seguridad\Acciones\AsignarRolCliente;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * personas.cliente_registrado_en_app (carga: usuario_id, persona_uuid, cliente_uuid, rol) → rol
 * `cliente` en el team de la empresa del evento. Consumidor idempotente.
 */
final class AsignarRolClienteRegistrado
{
    public const CONSUMIDOR = 'seguridad.rol_cliente_app';

    public function __construct(private readonly AsignarRolCliente $accion) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'personas.cliente_registrado_en_app' || $evento->empresaId === null) {
            return;
        }

        $usuarioId = $evento->carga['usuario_id'] ?? null;

        if (! is_int($usuarioId) && ! (is_string($usuarioId) && ctype_digit($usuarioId))) {
            return;
        }

        ProcesadorIdempotente::unaVez(self::CONSUMIDOR, $evento->uuid, function () use ($usuarioId): void {
            $this->accion->ejecutar((int) $usuarioId);
        });
    }
}
