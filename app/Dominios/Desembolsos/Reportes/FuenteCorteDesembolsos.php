<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Reportes;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/**
 * Asigna los desembolsos al corte de CARTERA abierto al cerrarlo (ADR 0005): un desembolso registrado
 * después del cierre, aunque su fecha valor sea anterior, se reporta en el siguiente corte (Extemporáneo).
 * desembolsos.corte_id es la única columna mutable de la tabla (una sola vez; trigger corelana_prohibir_modificacion_salvo_corte).
 */
final class FuenteCorteDesembolsos extends FuenteMovimientosCorteTabla
{
    public function clave(): string
    {
        return 'desembolsos.desembolsos';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cartera;
    }

    protected function tabla(): string
    {
        return 'desembolsos';
    }
}
