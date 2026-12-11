<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Originacion\Modelos\SolicitudCredito;

/**
 * Construye el contexto de elegibilidad de Fondeo a partir de una solicitud.
 *
 * plazoDias = ⌈plazo × 365 / periodos por año⌉ (aproximación en días naturales del plazo; aritmética
 * entera, sin float). Fecha = desembolso estimado. Moneda: MXN (las solicitudes no son multimoneda).
 */
final class ContextoElegibilidadSolicitud
{
    public static function de(SolicitudCredito $s): ContextoElegibilidad
    {
        $periodos = $s->frecuencia->periodosPorAnio();
        $plazoDias = intdiv($s->plazo * 365 + $periodos - 1, $periodos);

        return new ContextoElegibilidad(
            $s->producto_crediticio_id,
            $s->sucursal_id,
            (string) $s->monto_solicitado,
            $plazoDias,
            'MXN',
            $s->fecha_desembolso_estimada->format('Y-m-d'),
        );
    }
}
