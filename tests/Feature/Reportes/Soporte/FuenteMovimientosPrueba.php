<?php

declare(strict_types=1);

namespace Tests\Feature\Reportes\Soporte;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Servicios\FuenteMovimientosCorteTabla;

/** Fuente de movimientos falsa sobre una tabla temporal (empresa_id, corte_id, registrado_en, credito_id, monto). */
final class FuenteMovimientosPrueba extends FuenteMovimientosCorteTabla
{
    public function __construct(private readonly int $lote = 2) {}

    public function clave(): string
    {
        return 'movimientos_prueba';
    }

    public function tipoCorte(): TipoCorte
    {
        return TipoCorte::Cartera;
    }

    protected function tabla(): string
    {
        return 'movs_prueba_corte';
    }

    protected function tamanoLote(): int
    {
        return $this->lote;
    }
}
