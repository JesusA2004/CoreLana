<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Escuchas;

use App\Dominios\Comunicaciones\Datos\ContenidoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Entrega de avisos de Cobranza vía Comunicaciones (una vez por evento):
 *  - cobranza.alerta_generada → push + bandeja a cada destinatario (gestor y supervisores), prioridad alta.
 *  - cobranza.recordatorio_promesa → recordatorio al CLIENTE (push a la app y correo) con monto y fecha.
 * Un destinatario fuera de la empresa o sin canal se omite con log (nunca rompe al resto).
 */
final class NotificarCobranza
{
    public function __construct(private readonly ServicioNotificaciones $notificaciones) {}

    public function handle(EventoOutbox $evento): void
    {
        if (! in_array($evento->tipo, ['cobranza.alerta_generada', 'cobranza.recordatorio_promesa'], true) || $evento->empresaId === null) {
            return;
        }
        ProcesadorIdempotente::unaVez('cobranza.notificar', $evento->uuid, fn () => $evento->tipo === 'cobranza.alerta_generada'
            ? $this->alerta($evento)
            : $this->recordatorio($evento));
    }

    private function alerta(EventoOutbox $evento): void
    {
        $c = $evento->carga;
        $uuids = array_values(array_filter((array) ($c['destinatarios_usuarios_uuids'] ?? []), 'is_string'));
        $usuarios = DB::table('users')->whereIn('uuid', $uuids)->pluck('id', 'uuid');
        $contenido = new ContenidoNotificacion('Alerta de cobranza', '{{alerta.descripcion}}', CategoriaNotificacion::AlertaOperativa);
        $datos = ['alerta' => ['descripcion' => (string) ($c['descripcion'] ?? ''), 'gestor' => '', 'hora' => CarbonImmutable::now()->format('H:i')]];
        foreach ($uuids as $uuid) {
            $id = $usuarios[$uuid] ?? null;
            if ($id === null) {
                continue;
            }
            try {
                $this->notificaciones->notificar(DestinatarioNotificacion::usuario((int) $id), $contenido, $datos,
                    [CanalNotificacion::Push, CanalNotificacion::InApp], $evento->tipo.':'.$evento->uuid, PrioridadNotificacion::Alta,
                    ['pantalla' => 'alerta_cobranza', 'alerta_uuid' => (string) ($c['alerta_uuid'] ?? ''), 'tipo' => (string) ($c['tipo'] ?? '')],
                    'evento:'.$evento->tipo);
            } catch (ErrorComunicaciones $e) {
                Log::warning('cobranza.alerta.notificacion_omitida', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
            }
        }
    }

    private function recordatorio(EventoOutbox $evento): void
    {
        $c = $evento->carga;
        $personaId = $c['persona_id'] ?? null;
        if (! is_int($personaId)) {
            return;
        }
        $contenido = new ContenidoNotificacion(
            'Recordatorio de pago',
            'Te recordamos tu compromiso de pago por {{pago.monto}} el {{pago.fecha}} del crédito {{credito.folio}}.',
            CategoriaNotificacion::RecordatorioPago,
            'Recordatorio de tu compromiso de pago',
        );
        $folio = (string) (DB::table('creditos')->where('empresa_id', $evento->empresaId)->where('uuid', (string) ($c['credito_uuid'] ?? ''))->value('numero_contrato') ?? '');
        try {
            $this->notificaciones->notificar(DestinatarioNotificacion::persona($personaId), $contenido, [
                'pago' => ['monto' => (string) ($c['monto'] ?? ''), 'fecha' => (string) ($c['fecha_compromiso'] ?? '')],
                'credito' => ['folio' => $folio],
            ], [CanalNotificacion::Push, CanalNotificacion::Email], $evento->tipo.':'.$evento->uuid, PrioridadNotificacion::Normal,
                ['pantalla' => 'credito', 'credito_uuid' => (string) ($c['credito_uuid'] ?? '')], 'evento:'.$evento->tipo);
        } catch (ErrorComunicaciones $e) {
            Log::warning('cobranza.recordatorio.omitido', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
        }
    }
}
