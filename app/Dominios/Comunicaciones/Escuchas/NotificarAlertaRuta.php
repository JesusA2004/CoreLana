<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Escuchas;

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Dominios\Comunicaciones\Excepciones\ErrorComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * rutas.alerta_fuera_de_ruta → push + bandeja al gestor (aviso) y a sus responsables
 * (gerente/supervisor). rutas.alerta_cerrada → aviso de cierre a los mismos.
 *
 * Carga esperada (docs/comunicaciones.md; se consume a la defensiva):
 *   alerta_uuid, gestor_usuario_uuid, destinatarios_usuarios_uuids[] (responsables),
 *   descripcion?, ocurrida_en? (ISO-8601)
 */
final class NotificarAlertaRuta
{
    use ConsumidorOutbox;

    public function __construct(
        private readonly ServicioNotificaciones $notificaciones,
        private readonly ConfiguracionComunicaciones $configuracion,
    ) {}

    protected function tipos(): array
    {
        return ['rutas.alerta_fuera_de_ruta', 'rutas.inconsistencia_detectada', 'rutas.alerta_cerrada'];
    }

    protected function procesar(EventoOutbox $evento): void
    {
        $carga = $evento->carga;
        $gestorUuid = self::cadena($carga, ['gestor_usuario_uuid', 'usuario_gestor_uuid', 'gestor_uuid', 'usuario_uuid']);
        $responsables = [];

        // Contrato de Rutas v1 (docs/rutas.md): destinatarios = {gestor: [uuid], supervisores: [uuid]}.
        $destinatarios = $carga['destinatarios'] ?? null;
        if (is_array($destinatarios) && (isset($destinatarios['gestor']) || isset($destinatarios['supervisores']))) {
            foreach ((array) ($destinatarios['gestor'] ?? []) as $uuid) {
                if (is_string($uuid) && $uuid !== '') {
                    $gestorUuid ??= $uuid;
                }
            }
            foreach ((array) ($destinatarios['supervisores'] ?? []) as $uuid) {
                if (is_string($uuid) && $uuid !== '') {
                    $responsables[] = $uuid;
                }
            }
            unset($carga['destinatarios']);
        }

        foreach (['destinatarios_usuarios_uuids', 'responsables_usuarios_uuids', 'gerentes_usuarios_uuids', 'supervisores_usuarios_uuids', 'destinatarios_uuids', 'destinatarios'] as $clave) {
            foreach ((array) ($carga[$clave] ?? []) as $item) {
                $uuid = is_array($item) ? ($item['usuario_uuid'] ?? $item['uuid'] ?? null) : $item;
                if (is_string($uuid) && $uuid !== '') {
                    if (is_array($item) && ($item['rol'] ?? null) === 'gestor') {
                        $gestorUuid ??= $uuid;

                        continue;
                    }
                    $responsables[] = $uuid;
                }
            }
        }

        $uuids = array_values(array_unique(array_filter([$gestorUuid, ...$responsables])));
        $usuarios = DB::table('users')->whereIn('uuid', $uuids)->get(['id', 'uuid', 'name'])->keyBy('uuid');
        $ocurrida = self::cadena($carga, ['ocurrida_en', 'detectada_en', 'ocurrido_en', 'cerrada_en']);
        $zona = $this->configuracion->zonaHoraria((int) $evento->empresaId);
        $datos = ['alerta' => [
            'gestor' => $gestorUuid !== null ? (string) ($usuarios->get($gestorUuid)->name ?? '') : '',
            'descripcion' => self::cadena($carga, ['descripcion', 'motivo', 'tipo_alerta']) ?? 'Fuera de la ruta o geocerca asignada',
            'hora' => ($ocurrida !== null ? CarbonImmutable::parse($ocurrida) : CarbonImmutable::now())->setTimezone($zona)->format('H:i'),
        ]];
        $enlace = ['pantalla' => 'alerta_ruta', 'alerta_uuid' => self::cadena($carga, ['alerta_uuid', 'uuid']) ?? (string) $evento->agregadoId, 'tipo' => $evento->tipo];
        $abierta = $evento->tipo !== 'rutas.alerta_cerrada';

        $envios = [];
        if ($gestorUuid !== null) {
            $envios[$gestorUuid] = $abierta ? PlantillasPredeterminadas::ALERTA_RUTA_GESTOR : PlantillasPredeterminadas::ALERTA_CERRADA;
        }
        foreach ($responsables as $uuid) {
            if ($uuid !== $gestorUuid) {
                $envios[$uuid] = $abierta ? PlantillasPredeterminadas::ALERTA_RUTA_RESPONSABLE : PlantillasPredeterminadas::ALERTA_CERRADA;
            }
        }

        foreach ($envios as $uuid => $plantilla) {
            $usuarioId = $usuarios->get($uuid)->id ?? null;
            if ($usuarioId === null) {
                Log::warning('comunicaciones.alerta_ruta.destinatario_inexistente', ['evento' => $evento->uuid]);

                continue;
            }

            try {
                $this->notificaciones->notificar(
                    DestinatarioNotificacion::usuario((int) $usuarioId),
                    $plantilla,
                    $datos,
                    [CanalNotificacion::Push, CanalNotificacion::InApp],
                    $evento->tipo.':'.$evento->uuid,
                    $abierta ? PrioridadNotificacion::Alta : PrioridadNotificacion::Normal,
                    $enlace,
                    'evento:'.$evento->tipo,
                );
            } catch (ErrorComunicaciones $e) {
                Log::warning('comunicaciones.alerta_ruta.omitida', ['evento' => $evento->uuid, 'motivo' => $e->getMessage()]);
            }
        }
    }
}
