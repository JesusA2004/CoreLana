<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;

/** en_mesa_control → en_investigacion */
final class ValidarMesaControl
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, EstadoSolicitud::EnInvestigacion, $usuario, $motivo ?? 'Expediente validado por mesa de control');
    }
}
