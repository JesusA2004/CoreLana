<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Enums;

/** Clases base de nodo operativo. Cada empresa define sus tipos_nodo sobre estas. */
enum TipoBaseNodo: string
{
    case Fijo = 'fijo';
    case Movil = 'movil';
    case RutaCobranza = 'ruta_cobranza';
    case PuntoAtencion = 'punto_atencion';
    case PuntoPago = 'punto_pago';
    case ModuloTemporal = 'modulo_temporal';
    case OficinaAuxiliar = 'oficina_auxiliar';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Fijo => 'Nodo fijo',
            self::Movil => 'Unidad móvil',
            self::RutaCobranza => 'Ruta de cobranza',
            self::PuntoAtencion => 'Punto de atención',
            self::PuntoPago => 'Punto de pago',
            self::ModuloTemporal => 'Módulo temporal',
            self::OficinaAuxiliar => 'Oficina auxiliar',
        };
    }

    public function esMovil(): bool
    {
        return in_array($this, [self::Movil, self::RutaCobranza], true);
    }
}
