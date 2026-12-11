<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Cancelación (cancelada) o expiración (expirada) desde cualquier estado no final. Cancela el
 * contrato vigente (aun firmado: todavía no hay desembolso), retira el punto
 * de agenda pendiente y cierra la contrapropuesta pendiente como rechazada.
 */
final class CancelarSolicitud
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina, private readonly AgendaComite $agenda) {}

    public function ejecutar(SolicitudCredito $s, ?User $usuario, string $motivo, EstadoSolicitud $destino = EstadoSolicitud::Cancelada): SolicitudCredito
    {
        return $this->maquina->ejecutar($s, $destino, $usuario, $motivo, function (SolicitudCredito $fila) use ($motivo, $usuario) {
            $meta = [];
            $ahora = Carbon::now();

            $contrato = Contrato::query()->where('solicitud_credito_id', $fila->id)->where('estado', '<>', EstadoContrato::Cancelado->value)->lockForUpdate()->first();
            if ($contrato !== null) {
                // firmado_en se conserva (las firmas son historia); solo cambia el estado.
                $contrato->forceFill(['estado' => EstadoContrato::Cancelado, 'cancelado_en' => $ahora, 'motivo_cancelacion' => mb_substr($motivo, 0, 500)])->save();
                $meta['contrato_cancelado_uuid'] = $contrato->uuid;
            }

            Contrapropuesta::query()->where('solicitud_credito_id', $fila->id)->where('estado', 'pendiente')
                ->update(['estado' => 'rechazada', 'respondida_en' => $ahora, 'respuesta_registrada_por' => $usuario?->id, 'updated_at' => $ahora]);

            $punto = $this->agenda->resolverPendiente($fila, 'retirada');
            if ($punto !== null) {
                $meta['punto_agenda_uuid'] = $punto->uuid;
            }

            return $meta;
        });
    }
}
