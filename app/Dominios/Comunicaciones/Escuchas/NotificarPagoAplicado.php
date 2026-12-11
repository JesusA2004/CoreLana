<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Escuchas;

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\FormatoMensajes;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\Log;

/**
 * pagos.pago_aplicado → recibo por correo + push + bandeja al cliente (categoría
 * transaccional: obligatoria, no requiere consentimiento de comunicaciones).
 *
 * Carga esperada (contrato propuesto a Pagos, docs/comunicaciones.md):
 *   pago_uuid, credito_uuid, monto ("1250.00"), fecha (Y-m-d), cliente_persona_id,
 *   credito_folio?, folio_recibo?, recibo_uuid?
 * Si la persona no existe en la empresa (o faltan datos) no hace nada.
 */
final class NotificarPagoAplicado
{
    use ConsumidorOutbox;

    public function __construct(private readonly ServicioNotificaciones $notificaciones) {}

    protected function tipos(): array
    {
        return ['pagos.pago_aplicado'];
    }

    protected function procesar(EventoOutbox $evento): void
    {
        $c = $evento->carga;
        $persona = null;
        $personaId = self::cadena($c, ['cliente_persona_id', 'persona_id']);
        if ($personaId !== null && ctype_digit($personaId)) {
            $persona = Persona::query()->find((int) $personaId);
        }
        $personaUuid = self::cadena($c, ['cliente_persona_uuid', 'persona_uuid']);
        if ($persona === null && $personaUuid !== null) {
            $persona = Persona::query()->where('uuid', $personaUuid)->first();
        }

        $monto = self::cadena($c, ['monto', 'monto_total']);
        if (! $persona instanceof Persona || $monto === null) {
            Log::info('comunicaciones.pago_aplicado.sin_destinatario', ['evento' => $evento->uuid]);

            return;
        }

        $fecha = self::cadena($c, ['fecha', 'fecha_valor', 'fecha_pago']);
        $pagoUuid = self::cadena($c, ['pago_uuid']) ?? $evento->uuid;

        try {
            $this->notificaciones->notificar(
                DestinatarioNotificacion::persona($persona->id),
                PlantillasPredeterminadas::RECIBO_PAGO,
                [
                    'pago' => [
                        'monto' => FormatoMensajes::moneda($monto),
                        'fecha' => $fecha !== null ? FormatoMensajes::fecha($fecha) : '',
                        'folio_recibo' => self::cadena($c, ['folio_recibo', 'recibo_folio']) ?? '',
                    ],
                    'credito' => ['folio' => self::cadena($c, ['credito_folio', 'folio_credito']) ?? ''],
                ],
                [CanalNotificacion::Email, CanalNotificacion::Push, CanalNotificacion::InApp],
                'pagos.pago_aplicado:'.$pagoUuid,
                enlace: array_filter([
                    'pantalla' => 'pago',
                    'pago_uuid' => $pagoUuid,
                    'credito_uuid' => self::cadena($c, ['credito_uuid']),
                    'recibo_uuid' => self::cadena($c, ['recibo_uuid']),
                ], fn ($v) => $v !== null),
                origen: 'evento:'.$evento->tipo,
            );
        } catch (ErrorComunicaciones $e) {
            Log::warning('comunicaciones.pago_aplicado.omitido', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
        }
    }
}
