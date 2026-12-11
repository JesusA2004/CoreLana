<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/**
 * Corte de las filas de aplicación (pago × cuota × concepto, incluidas las de REVERSO): base de la
 * exportación Lendus Ingresos Cobranza. registrado_en = instante de la aplicación / del reverso.
 */
final class FuenteCorteAplicacionesPago extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'pagos.aplicaciones_pago';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cobranza;
    }

    protected function tabla(): string
    {
        return 'aplicaciones_pago';
    }
}
