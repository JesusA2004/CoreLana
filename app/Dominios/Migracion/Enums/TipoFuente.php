<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Enums;

/**
 * Fuente de un lote de migración (docs/migracion.md §2). Orden recomendado de carga:
 * empleados → colocacion → cartera → cobranza.
 */
enum TipoFuente: string
{
    /** Reporte de empleados de Lendus → colaboradores (Personas) y, opcionalmente, usuarios. */
    case Empleados = 'empleados';
    /** Analítico de saldos al corte + calendario remanente → personas, clientes y créditos con saldos de apertura. */
    case Cartera = 'cartera';
    /** Reporte de colocación → datos de originación de referencia (fecha de desembolso, montos, descuentos). */
    case Colocacion = 'colocacion';
    /** Ingresos de cobranza → pagos históricos de referencia (no se re-aplican). */
    case Cobranza = 'cobranza';

    /** Tipo de registro de la fila principal de la fuente. */
    public function tipoRegistro(): string
    {
        return match ($this) {
            self::Empleados => 'empleado',
            self::Cartera => 'credito',
            self::Colocacion => 'colocacion',
            self::Cobranza => 'cobranza',
        };
    }
}
