<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;

/**
 * dictaminada → en_comite: agrega la solicitud a la agenda de una sesión ABIERTA de un comité
 * de la empresa o de la sucursal de la solicitud. Una solicitud que no requería comité puede
 * escalarse; desde ese momento solo el comité la resuelve.
 */
final class EnviarAComite
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina, private readonly AgendaComite $agenda) {}

    public function ejecutar(SolicitudCredito $s, SesionComite $sesion, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, EstadoSolicitud::EnComite, $usuario, $motivo ?? 'Turnada a comité', function (SolicitudCredito $fila) use ($sesion) {
            /** @var SesionComite $sesionBloqueada */
            $sesionBloqueada = SesionComite::query()->with('comite')->whereKey($sesion->id)->lockForUpdate()->firstOrFail();
            if ($sesionBloqueada->estado !== 'abierta') {
                throw ErrorOriginacion::conflicto('La sesión de comité está cerrada.', 'sesion_cerrada');
            }
            $comite = $sesionBloqueada->comite;
            if (! $comite->activo || ($comite->sucursal_id !== null && $comite->sucursal_id !== $fila->sucursal_id)) {
                throw ErrorOriginacion::validacion(['sesion' => ['El comité no está activo o no corresponde a la sucursal de la solicitud.']]);
            }

            $punto = $this->agenda->agregar($sesionBloqueada, $fila);
            $fila->forceFill(['instancia_aprobacion' => Catalogos::INSTANCIA_COMITE, 'aprobaciones_requeridas' => 1])->save();

            return ['sesion_comite_uuid' => $sesionBloqueada->uuid, 'punto_agenda_uuid' => $punto->uuid];
        });
    }
}
