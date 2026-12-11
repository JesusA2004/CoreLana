<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\DevolucionSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Mesa de control / análisis → devuelta_a_promotor con observaciones (registro inmutable).
 * El promotor corrige (monto/plazo/frecuencia editables en este estado) y reenvía a mesa.
 */
final class DevolverAPromotor
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, string $observaciones): DevolucionSolicitud
    {
        $devolucion = null;
        $this->maquina->ejecutar($s, EstadoSolicitud::DevueltaAPromotor, $usuario, $observaciones, function (SolicitudCredito $fila) use ($usuario, $observaciones, &$devolucion) {
            $devolucion = DevolucionSolicitud::create([
                'solicitud_credito_id' => $fila->id,
                'estado_origen' => $fila->estado->value,
                'observaciones' => $observaciones,
                'devuelto_por' => $usuario->id,
                'devuelto_en' => Carbon::now(),
            ]);

            return ['devolucion_uuid' => $devolucion->uuid, 'estado_origen' => $fila->estado->value];
        });

        /** @var DevolucionSolicitud $devolucion */
        return $devolucion;
    }
}
