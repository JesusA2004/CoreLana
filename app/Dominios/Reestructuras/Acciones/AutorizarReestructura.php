<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\AutorizacionReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Voto de autorización (o rechazo). Autorizar: Autorizador::verificarAprobacion con el permiso
 * reestructuras.<tipo>.autorizar, el ámbito de la solicitud y el monto (segregación: nadie autoriza
 * lo propio; límite por monto). Un voto por persona; con autorizaciones_requeridas = 2 (dual) hacen
 * falta dos personas distintas, ambas ≠ solicitante. Al completar → autorizada. Un rechazo → rechazada.
 */
final class AutorizarReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ApoyoSolicitudes $apoyo,
        private readonly MaquinaEstadosReestructura $maquina,
        private readonly Auditoria $auditoria,
    ) {}

    public function autorizar(SolicitudReestructura $s, User $aprobador, ?string $comentario = null): SolicitudReestructura
    {
        $s->loadMissing('simulacionVigente');
        $monto = $s->montoAutorizacion();
        $permiso = $s->tipo->permisoAutorizar();
        $this->autorizador->verificarAprobacion($aprobador, $s->solicitado_por, $permiso, $s->ambito(), $monto);

        return DB::transaction(function () use ($s, $aprobador, $comentario, $monto, $permiso): SolicitudReestructura {
            $this->apoyo->bloquear($s);
            $this->exigirEnAutorizacion($s, EstadoSolicitudReestructura::Autorizada);
            $this->votar($s, $aprobador, 'autorizar', $comentario, (string) $monto, $permiso);
            $votos = AutorizacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->where('decision', 'autorizar')->count();
            if ($votos >= $s->autorizaciones_requeridas) {
                $this->maquina->cambiar($s, EstadoSolicitudReestructura::Autorizada, $comentario, $aprobador->id, [], ['votos' => $votos]);
            }

            return $s->refresh();
        });
    }

    public function rechazar(SolicitudReestructura $s, User $aprobador, string $motivo): SolicitudReestructura
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorReestructura('motivo_requerido', 'El motivo del rechazo es obligatorio.');
        }
        $this->autorizador->verificarAprobacion($aprobador, $s->solicitado_por, Permisos::SOLICITUD_RECHAZAR, $s->ambito());

        return DB::transaction(function () use ($s, $aprobador, $motivo): SolicitudReestructura {
            $this->apoyo->bloquear($s);
            $this->exigirEnAutorizacion($s, EstadoSolicitudReestructura::Rechazada);
            $this->votar($s, $aprobador, 'rechazar', $motivo, null, Permisos::SOLICITUD_RECHAZAR);
            $this->maquina->cambiar($s, EstadoSolicitudReestructura::Rechazada, $motivo, $aprobador->id, ['motivo_cierre' => mb_substr($motivo, 0, 1000)]);

            return $s->refresh();
        });
    }

    private function exigirEnAutorizacion(SolicitudReestructura $s, EstadoSolicitudReestructura $destino): void
    {
        if ($s->estado !== EstadoSolicitudReestructura::EnAutorizacion) {
            throw ErrorReestructura::transicionInvalida($s->estado->value, $destino->value);
        }
    }

    private function votar(SolicitudReestructura $s, User $u, string $decision, ?string $comentario, ?string $monto, string $permiso): void
    {
        if (AutorizacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->where('usuario_id', $u->id)->exists()) {
            throw new ErrorReestructura('voto_duplicado', 'Esta persona ya votó la solicitud: la autorización dual requiere personas distintas.', null, 409);
        }
        $voto = AutorizacionReestructura::query()->create([
            'solicitud_reestructura_id' => $s->id,
            'usuario_id' => $u->id,
            'decision' => $decision,
            'comentario' => $comentario !== null ? mb_substr($comentario, 0, 1000) : null,
            'monto_evaluado' => $monto,
            'permiso' => $permiso,
        ]);
        $this->auditoria->registrar('reestructuras.solicitud.voto', $s, null, ['decision' => $decision, 'monto' => $monto], ['voto_uuid' => $voto->uuid]);
    }
}
