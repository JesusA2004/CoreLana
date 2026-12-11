<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/**
 * Corte de los reversos ejecutados (registrado_en se fija al ejecutar; los solicitados tienen NULL y
 * no entran). El trigger reversos_pago_proteger permite corte_id solo NULL → valor.
 */
final class FuenteCorteReversosPago extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'pagos.reversos_pago';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cobranza;
    }

    protected function tabla(): string
    {
        return 'reversos_pago';
    }
}
