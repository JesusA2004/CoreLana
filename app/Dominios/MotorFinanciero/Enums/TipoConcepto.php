<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Conceptos financieros que componen una cuota o un saldo. El orden de prelación
 * de aplicación de pagos se configura por versión de producto usando estos códigos.
 */
enum TipoConcepto: string
{
    case Capital = 'capital';
    case InteresOrdinario = 'interes_ordinario';
    case IvaInteresOrdinario = 'iva_interes_ordinario';
    case InteresMoratorio = 'interes_moratorio';
    case IvaInteresMoratorio = 'iva_interes_moratorio';
    case Comision = 'comision';
    case IvaComision = 'iva_comision';
    case Seguro = 'seguro';
    case IvaSeguro = 'iva_seguro';
    case CargoInicial = 'cargo_inicial';
    case CargoAdicional = 'cargo_adicional';
    case IvaCargo = 'iva_cargo';

    /**
     * Concepto de IVA que corresponde a este concepto (null si el concepto no causa IVA
     * por naturaleza, como el capital, o si ya es un IVA).
     */
    public function tipoIva(): ?self
    {
        return match ($this) {
            self::InteresOrdinario => self::IvaInteresOrdinario,
            self::InteresMoratorio => self::IvaInteresMoratorio,
            self::Comision => self::IvaComision,
            self::Seguro => self::IvaSeguro,
            self::CargoInicial, self::CargoAdicional => self::IvaCargo,
            default => null,
        };
    }

    public function esIva(): bool
    {
        return in_array($this, [
            self::IvaInteresOrdinario,
            self::IvaInteresMoratorio,
            self::IvaComision,
            self::IvaSeguro,
            self::IvaCargo,
        ], true);
    }

    /**
     * Prelación por defecto (de lo primero que se cubre a lo último). Cada versión de
     * producto puede definir la suya; esta es solo una referencia razonable.
     *
     * @return list<self>
     */
    public static function prelacionPorDefecto(): array
    {
        return [
            self::IvaInteresMoratorio,
            self::InteresMoratorio,
            self::IvaComision,
            self::Comision,
            self::IvaCargo,
            self::CargoAdicional,
            self::CargoInicial,
            self::IvaSeguro,
            self::Seguro,
            self::IvaInteresOrdinario,
            self::InteresOrdinario,
            self::Capital,
        ];
    }
}
