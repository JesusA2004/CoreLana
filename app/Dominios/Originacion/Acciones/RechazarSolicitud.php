<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\MotivoRechazo;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\RegistroRechazos;
use App\Models\User;

/**
 * Rechazo con motivo de catálogo (activo) + texto libre, desde mesa de control, investigación,
 * análisis, dictaminada o comité. Deja un registro inmutable (rechazos_solicitud) consultable
 * por persona. Si estaba en agenda de comité, el punto se resuelve como rechazado.
 */
final class RechazarSolicitud
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly AgendaComite $agenda,
        private readonly RegistroRechazos $rechazos,
    ) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, MotivoRechazo $motivo, string $comentario): SolicitudCredito
    {
        if (! $motivo->activo) {
            throw ErrorOriginacion::validacion(['motivo' => ['El motivo de rechazo está inactivo.']]);
        }

        return $this->maquina->ejecutar($s, EstadoSolicitud::Rechazada, $usuario, "[{$motivo->clave}] {$comentario}", function (SolicitudCredito $fila) use ($usuario, $motivo, $comentario) {
            $rechazo = $this->rechazos->registrar($fila, $motivo, $comentario, $usuario);
            $punto = $this->agenda->resolverPendiente($fila, 'rechazada');

            return array_filter([
                'rechazo_uuid' => $rechazo->uuid,
                'motivo' => $motivo->clave,
                'categoria' => $motivo->categoria,
                'instancia' => $rechazo->instancia,
                'punto_agenda_uuid' => $punto?->uuid,
            ]);
        });
    }
}
