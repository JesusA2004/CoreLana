<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/**
 * Tratamiento del gasto en los KPI de Reportes (docs/analisis-lendus-reportes.md D.5 y F.6).
 * La clasificación concreta (renta, combustible, nómina…) es un catálogo configurable por
 * empresa (clasificaciones_gasto) que apunta a uno de estos tipos.
 */
enum TipoKpiGasto: string
{
    case Opex = 'opex';
    case NominaEmpleado = 'nomina_empleado';
    case NominaCubiertaNoi = 'nomina_cubierta_noi';
    case FondeoIntersucursal = 'fondeo_intersucursal';
    case ExcedenteCorporativo = 'excedente_corporativo';
    case Polizas = 'polizas';
    case OtroExcluido = 'otro_excluido';

    /** Valor por omisión de la bandera cuenta_para_opex al crear una clasificación. */
    public function cuentaParaOpexPorDefecto(): bool
    {
        return $this === self::Opex;
    }
}
