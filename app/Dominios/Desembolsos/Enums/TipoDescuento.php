<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Enums;

/**
 * Tipo de descuento al desembolso, con su columna de la exportación Lendus de Colocación y el concepto
 * del evento contable `desembolso.ejecutado` (cargo @medio_pago / abono a la cuenta del concepto).
 */
enum TipoDescuento: string
{
    case Comision = 'comision';
    case Seguro = 'seguro';
    case CargoInicial = 'cargo_inicial';
    case LiquidacionCredito = 'liquidacion_credito';
    case GarantiaLiquida = 'garantia_liquida';
    case Otro = 'otro';

    /** Columna Lendus B.1: Apertura (61), Seguro (60), subproductos (63), refinanciamiento (62), Garantia (59), personalizados (64). */
    public function categoriaLendus(): string
    {
        return match ($this) {
            self::Comision => 'apertura',
            self::Seguro => 'seguro',
            self::CargoInicial => 'subproductos',
            self::LiquidacionCredito => 'refinanciamiento',
            self::GarantiaLiquida => 'garantia',
            self::Otro => 'otros',
        };
    }

    /** Concepto contable del importe (sin IVA). */
    public function conceptoContable(): string
    {
        return match ($this) {
            self::Comision => 'comision_apertura',
            self::Seguro => 'seguro',
            self::CargoInicial => 'cargo_inicial',
            self::LiquidacionCredito => 'liquidacion_credito',
            self::GarantiaLiquida => 'garantia_liquida',
            self::Otro => 'otros_descuentos',
        };
    }

    public function conceptoContableIva(): ?string
    {
        return match ($this) {
            self::Comision => 'iva_comision',
            self::Seguro => 'iva_seguro',
            self::CargoInicial => 'iva_cargo',
            default => null,
        };
    }

    /** Se captura manualmente (los de producto vienen de las condiciones aprobadas). */
    public function esManual(): bool
    {
        return $this === self::GarantiaLiquida || $this === self::Otro;
    }
}
