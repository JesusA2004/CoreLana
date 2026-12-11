<?php

namespace App\Dominios\Originacion\Enums;

/**
 * Incumplimientos de política que pueden autorizarse como excepción (permiso
 * originacion.excepcion.autorizar + justificación + auditoría). Bloqueos, conflictos de
 * interés y rangos del producto NUNCA son exceptuables.
 */
enum TipoExcepcion: string
{
    case Elegibilidad = 'elegibilidad';
    case Exposicion = 'exposicion';
    case CapacidadPago = 'capacidad_pago';
    case Garantias = 'garantias';
}
