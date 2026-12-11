<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;

/** captura | devuelta_a_promotor → en_mesa_control (el promotor envía o reenvía el expediente) */
final class EnviarARevision
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, EstadoSolicitud::EnMesaControl, $usuario, $motivo ?? 'Enviada a mesa de control');
    }
}
