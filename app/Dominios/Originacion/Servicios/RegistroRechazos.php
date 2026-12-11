<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\MotivoRechazo;
use App\Dominios\Originacion\Modelos\RechazoSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Registro inmutable del rechazo (antes de que la máquina aplique el estado rechazada).
 * Instancia según el estado al rechazar: en_mesa_control → mesa_control; en_comite → comite;
 * investigación/análisis/dictaminada → analisis.
 */
final class RegistroRechazos
{
    public function registrar(SolicitudCredito $fila, ?MotivoRechazo $motivo, string $comentario, ?User $usuario, ?string $instancia = null): RechazoSolicitud
    {
        return RechazoSolicitud::create([
            'solicitud_credito_id' => $fila->id,
            'persona_id' => $fila->persona_id,
            'cliente_id' => $fila->cliente_id,
            'motivo_rechazo_id' => $motivo?->id,
            'motivo_clave' => $motivo?->clave,
            'categoria' => $motivo === null ? 'otro' : $motivo->categoria,
            'comentario' => $comentario,
            'instancia' => $instancia ?? match ($fila->estado) {
                EstadoSolicitud::EnMesaControl => 'mesa_control',
                EstadoSolicitud::EnComite => 'comite',
                default => 'analisis',
            },
            'estado_al_rechazar' => $fila->estado->value,
            'rechazado_por' => $usuario?->id,
            'rechazado_en' => Carbon::now(),
        ]);
    }
}
