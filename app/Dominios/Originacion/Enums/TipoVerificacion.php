<?php

namespace App\Dominios\Originacion\Enums;

enum TipoVerificacion: string
{
    case Bloqueos = 'bloqueos';
    case ConflictoInteres = 'conflicto_interes';
    case Elegibilidad = 'elegibilidad';
    case RangosProducto = 'rangos_producto';
    case Exposicion = 'exposicion';
    case Garantias = 'garantias';
    case CapacidadPago = 'capacidad_pago';

    /**
     * Tipo de excepción que la cubre (null = no exceptuable).
     */
    public function excepcion(): ?TipoExcepcion
    {
        return match ($this) {
            self::Elegibilidad => TipoExcepcion::Elegibilidad,
            self::Exposicion => TipoExcepcion::Exposicion,
            self::CapacidadPago => TipoExcepcion::CapacidadPago,
            self::Garantias => TipoExcepcion::Garantias,
            default => null,
        };
    }
}
