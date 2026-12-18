<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Escuchas;

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\FormatoMensajes;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas as T;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Avisos push + bandeja a la app del GESTOR por hechos operativos (cada uno una vez por evento y
 * destinatario: clave de idempotencia = tipo:uuid_evento:usuario):
 *
 *  rutas.gestor_asignado            → al gestor asignado (titular/suplente)          destino ruta_del_dia
 *  rutas.cobertura_autorizada       → al gestor volante que cubrirá la ruta           destino cobertura
 *  rutas.rotacion_ejecutada         → a cada gestor entrante de la rotación           destino ruta_del_dia
 *  creditos.cartera_traspasada      → al gestor destino del traspaso                  destino cartera
 *  cobranza.recordatorio_promesa    → al gestor titular del crédito si vence HOY      destino promesa
 *  sincronizacion.revision_resuelta → al gestor que capturó la operación offline       destino revision
 *  caja.entrega_pendiente           → a los destinatarios (quien entregó/recibe/encargado) destino entrega_caja
 *
 * La alerta de geocerca la envía NotificarAlertaRuta. Solo identificadores en el enlace (sin PII).
 * Un destinatario inexistente o sin consentimiento no detiene a los demás.
 */
final class NotificarOperacionGestor
{
    use ConsumidorOutbox;

    public function __construct(
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    protected function tipos(): array
    {
        return [
            'rutas.gestor_asignado', 'rutas.cobertura_autorizada', 'rutas.rotacion_ejecutada', 'creditos.cartera_traspasada',
            'cobranza.recordatorio_promesa', 'sincronizacion.revision_resuelta', 'caja.entrega_pendiente',
        ];
    }

    protected function procesar(EventoOutbox $evento): void
    {
        $c = $evento->carga;
        $empresaId = (int) $evento->empresaId;

        match ($evento->tipo) {
            'rutas.gestor_asignado' => $this->avisar($evento, self::cadena($c, ['gestor_uuid']), T::RUTA_ASIGNADA,
                ['ruta' => ['clave' => (string) ($c['ruta_clave'] ?? ''), 'rol' => (string) ($c['rol'] ?? 'titular')]],
                ['pantalla' => 'ruta_dia', 'ruta_uuid' => (string) ($c['ruta_uuid'] ?? '')]),

            'rutas.cobertura_autorizada' => $this->avisar($evento, self::cadena($c, ['gestor_volante_uuid']), T::COBERTURA_ASIGNADA, [
                'ruta' => ['clave' => (string) (DB::table('rutas')->where('empresa_id', $empresaId)->where('uuid', (string) ($c['ruta_uuid'] ?? ''))->value('clave') ?? ''), 'rol' => 'volante'],
                'cobertura' => ['desde' => $this->fechaHora($empresaId, $c['desde'] ?? null), 'hasta' => isset($c['hasta']) ? $this->fechaHora($empresaId, $c['hasta']) : 'sin fecha de fin'],
            ], ['pantalla' => 'cobertura', 'cobertura_uuid' => (string) ($c['cobertura_uuid'] ?? '')]),

            'rutas.rotacion_ejecutada' => $this->rotacion($evento),

            'creditos.cartera_traspasada' => $this->avisarId($evento, $c['destino_usuario_id'] ?? null, T::CARTERA_TRASPASADA,
                ['cartera' => ['creditos' => (string) (int) ($c['procesados'] ?? 0), 'folio' => (string) ($c['folio'] ?? '')]],
                ['pantalla' => 'cartera', 'traspaso_uuid' => (string) ($c['traspaso_uuid'] ?? '')]),

            'cobranza.recordatorio_promesa' => $this->promesa($evento),

            'sincronizacion.revision_resuelta' => $this->avisar($evento, self::cadena($c, ['gestor_uuid']), T::REVISION_RESUELTA,
                ['revision' => ['tipo' => str_replace('_', ' ', (string) ($c['tipo'] ?? 'campo'))]],
                ['pantalla' => 'revision', 'operacion_uuid' => (string) ($c['operacion_uuid'] ?? '')]),

            'caja.entrega_pendiente' => $this->entregaPendiente($evento),

            default => null,
        };
    }

    private function rotacion(EventoOutbox $evento): void
    {
        foreach ((array) ($evento->carga['movimientos'] ?? []) as $m) {
            if (is_array($m)) {
                $this->avisar($evento, self::cadena($m, ['gestor_entrante_uuid']), T::RUTA_ASIGNADA,
                    ['ruta' => ['clave' => (string) ($m['ruta_clave'] ?? ''), 'rol' => 'titular']],
                    ['pantalla' => 'ruta_dia', 'ruta_uuid' => (string) ($m['ruta_uuid'] ?? '')]);
            }
        }
    }

    /** Solo si la promesa vence HOY (fecha local de la empresa): al gestor titular vigente del crédito. */
    private function promesa(EventoOutbox $evento): void
    {
        $c = $evento->carga;
        $empresaId = (int) $evento->empresaId;
        $hoy = CarbonImmutable::now()->setTimezone($this->configuracion->zonaHoraria($empresaId))->toDateString();

        if (($c['fecha_compromiso'] ?? null) !== $hoy) {
            return;
        }

        $credito = DB::table('creditos')->where('empresa_id', $empresaId)->where('uuid', (string) ($c['credito_uuid'] ?? ''))->first(['id', 'numero_contrato']);

        if ($credito === null) {
            return;
        }

        $gestorId = DB::table('asignaciones_cartera')->where('empresa_id', $empresaId)->where('credito_id', $credito->id)
            ->whereNull('vigente_hasta')->orderByRaw("CASE WHEN rol = 'titular' THEN 0 ELSE 1 END")->orderByDesc('vigente_desde')->value('usuario_id');

        $this->avisarId($evento, $gestorId, T::PROMESA_VENCE_HOY, [
            'promesa' => ['monto' => FormatoMensajes::moneda((string) ($c['monto'] ?? '0')), 'fecha' => FormatoMensajes::fecha($hoy)],
            'credito' => ['folio' => (string) ($credito->numero_contrato ?? '')],
        ], ['pantalla' => 'promesa', 'promesa_uuid' => (string) ($c['promesa_uuid'] ?? ''), 'credito_uuid' => (string) ($c['credito_uuid'] ?? '')]);
    }

    private function entregaPendiente(EventoOutbox $evento): void
    {
        $c = $evento->carga;

        foreach ((array) ($c['destinatarios'] ?? []) as $uuid) {
            if (is_string($uuid) && $uuid !== '') {
                $this->avisar($evento, $uuid, T::ENTREGA_CAJA_PENDIENTE, [
                    'caja' => ['monto' => FormatoMensajes::moneda((string) ($c['monto'] ?? '0')), 'minutos' => (string) (int) ($c['minutos'] ?? 0)],
                ], ['pantalla' => 'entrega_caja', 'entrega_uuid' => (string) ($c['entrega'] ?? '')], PrioridadNotificacion::Alta);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, string>  $enlace
     */
    private function avisar(EventoOutbox $evento, ?string $usuarioUuid, string $plantilla, array $datos, array $enlace, PrioridadNotificacion $prioridad = PrioridadNotificacion::Normal): void
    {
        $id = $usuarioUuid === null ? null : DB::table('users')->where('uuid', $usuarioUuid)->value('id');
        $this->avisarId($evento, $id, $plantilla, $datos, $enlace, $prioridad);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array<string, string>  $enlace
     */
    private function avisarId(EventoOutbox $evento, mixed $usuarioId, string $plantilla, array $datos, array $enlace, PrioridadNotificacion $prioridad = PrioridadNotificacion::Normal): void
    {
        if (! is_numeric($usuarioId)) {
            Log::info('comunicaciones.operacion_gestor.sin_destinatario', ['evento' => $evento->uuid, 'tipo' => $evento->tipo]);

            return;
        }

        try {
            $this->notificaciones->notificar(
                DestinatarioNotificacion::usuario((int) $usuarioId),
                $plantilla,
                $datos,
                [CanalNotificacion::Push, CanalNotificacion::InApp],
                $evento->tipo.':'.$evento->uuid.':'.(int) $usuarioId,
                $prioridad,
                $enlace,
                'evento:'.$evento->tipo,
            );
        } catch (ErrorComunicaciones $e) {
            Log::warning('comunicaciones.operacion_gestor.omitida', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
        }
    }

    private function fechaHora(int $empresaId, mixed $valor): string
    {
        if (! is_string($valor) || $valor === '') {
            return '';
        }

        return CarbonImmutable::parse($valor)->setTimezone($this->configuracion->zonaHoraria($empresaId))->format('d/m/Y H:i');
    }
}
