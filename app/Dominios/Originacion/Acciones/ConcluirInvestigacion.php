<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;

/**
 * en_investigacion → en_analisis ("registrar_investigacion"). Exige al menos una visita
 * realizada y ninguna visita programada pendiente.
 */
final class ConcluirInvestigacion
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, EstadoSolicitud::EnAnalisis, $usuario, $motivo ?? 'Investigación concluida', function (SolicitudCredito $fila) {
            $visitas = VisitaInvestigacion::query()->where('solicitud_credito_id', $fila->id)->get();
            if ($visitas->where('estado', 'programada')->isNotEmpty()) {
                throw ErrorOriginacion::conflicto('Hay visitas programadas sin resultado: registre o cancele cada visita.', 'visitas_pendientes');
            }
            $realizadas = $visitas->where('estado', 'realizada');
            if ($realizadas->isEmpty()) {
                throw ErrorOriginacion::conflicto('La investigación requiere al menos una visita realizada.', 'sin_visitas');
            }

            return ['visitas_realizadas' => $realizadas->pluck('uuid')->values()->all()];
        });
    }
}
