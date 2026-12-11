<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/**
 * Asigna los movimientos de caja al corte de CAJA al cerrarlo (ADR 0005): lo registrado después del
 * instante de cierre (aunque su fecha_valor sea anterior) se reporta en el siguiente corte.
 * movimientos_caja solo admite ese cambio (trigger corelana_prohibir_modificacion_salvo_corte).
 */
final class FuenteCorteMovimientosCaja extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'caja.movimientos_caja';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Caja;
    }

    protected function tabla(): string
    {
        return 'movimientos_caja';
    }
}
