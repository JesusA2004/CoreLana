<?php

namespace App\Dominios\Productos\Modelos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;

/**
 * Cargo configurable: comisión de apertura, cargos al inicio (descontados o financiados),
 * cargos periódicos y cargos eventuales (p. ej. gastos de cobranza).
 * tipo_concepto ∈ {comision, cargo_inicial, cargo_adicional} (TipoConcepto del motor).
 *
 * @property TipoConcepto $tipo_concepto
 */
class CargoProducto extends ConceptoConfigurable
{
    protected $table = 'cargos_producto';

    public const TIPOS_CONCEPTO = [TipoConcepto::Comision, TipoConcepto::CargoInicial, TipoConcepto::CargoAdicional];

    public static function campos(): array
    {
        return [...self::CAMPOS_COMUNES, 'tipo_concepto'];
    }

    protected function casts(): array
    {
        return [...parent::casts(), 'tipo_concepto' => TipoConcepto::class];
    }
}
