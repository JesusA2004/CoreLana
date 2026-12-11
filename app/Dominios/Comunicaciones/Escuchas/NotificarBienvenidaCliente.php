<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Escuchas;

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * personas.cliente_registrado_en_app (carga: usuario_id, persona_uuid, cliente_uuid, rol)
 * → bienvenida en bandeja, push y correo.
 */
final class NotificarBienvenidaCliente
{
    use ConsumidorOutbox;

    public function __construct(private readonly ServicioNotificaciones $notificaciones) {}

    protected function tipos(): array
    {
        return ['personas.cliente_registrado_en_app'];
    }

    protected function procesar(EventoOutbox $evento): void
    {
        $usuarioId = $evento->carga['usuario_id'] ?? null;
        if (! is_int($usuarioId) && ! (is_string($usuarioId) && ctype_digit($usuarioId))) {
            return;
        }

        if (! DB::table('users')->where('id', (int) $usuarioId)->exists()) {
            return;
        }

        try {
            $this->notificaciones->notificar(
                DestinatarioNotificacion::usuario((int) $usuarioId),
                PlantillasPredeterminadas::BIENVENIDA,
                [],
                [CanalNotificacion::InApp, CanalNotificacion::Push, CanalNotificacion::Email],
                'personas.cliente_registrado_en_app:'.$evento->uuid,
                enlace: ['pantalla' => 'inicio'],
                origen: 'evento:'.$evento->tipo,
            );
        } catch (ErrorComunicaciones $e) {
            Log::warning('comunicaciones.bienvenida.omitida', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
        }
    }
}
