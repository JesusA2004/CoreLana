<?php

namespace App\Dominios\Contabilidad\Enums;

enum TipoPoliza: string
{
    case Diario = 'diario';
    case Ingreso = 'ingreso';
    case Egreso = 'egreso';
    case Ajuste = 'ajuste';
    case Cierre = 'cierre';
    case Reverso = 'reverso';

    /**
     * Letra del prefijo del folio: D-2026-000001, I-2026-..., etc.
     */
    public function letra(): string
    {
        return match ($this) {
            self::Diario => 'D',
            self::Ingreso => 'I',
            self::Egreso => 'E',
            self::Ajuste => 'A',
            self::Cierre => 'C',
            self::Reverso => 'R',
        };
    }

    /**
     * Tipos que se pueden capturar manualmente (el reverso solo lo genera ServicioPolizas::reversar).
     *
     * @return list<self>
     */
    public static function manuales(): array
    {
        return [self::Diario, self::Ingreso, self::Egreso, self::Ajuste, self::Cierre];
    }
}
