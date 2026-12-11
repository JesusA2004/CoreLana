<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/**
 * Asigna los movimientos del libro del crédito al corte de CARTERA al cerrarlo (ADR 0005). Un movimiento
 * registrado después del instante de cierre, aunque su fecha_valor sea anterior, queda sin corte y lo toma
 * el siguiente. movimientos_credito solo admite ese cambio (trigger corelana_prohibir_modificacion_salvo_corte).
 * El snapshot de cartera (ProveedorSnapshotCarteraCreditos) se calcula con estos movimientos.
 */
final class FuenteCorteMovimientosCredito extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'creditos.movimientos_credito';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cartera;
    }

    protected function tabla(): string
    {
        return 'movimientos_credito';
    }
}
