<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;

/**
 * Categoría de reporte de un concepto de cuota (paridad Lendus B.3 columnas 55-140 y B.2 22-30).
 * El motor solo conoce TipoConcepto (prelación); la categoría distingue además el MOMENTO del cargo:
 *  - cargo_inicial:     cargos de inicio/primer pago exigibles en cuota (p. ej. «acuerdo con cliente»).
 *  - cargo_calendario:  comisión/cargo periódico por cuota (en la tabla de amortización).
 *  - cargo_vencimiento: penalización fija por atraso (distinta del interés moratorio).
 *  - cargo_evento:      cargos por evento (gastos de cobranza, reposición...).
 * Cada una con su IVA. Garantía líquida y saldo a favor no son conceptos de cuota (columnas propias
 * en saldos_credito).
 */
enum CategoriaConcepto: string
{
    case Capital = 'capital';
    case InteresOrdinario = 'interes_ordinario';
    case IvaInteresOrdinario = 'iva_interes_ordinario';
    case InteresMoratorio = 'interes_moratorio';
    case IvaInteresMoratorio = 'iva_interes_moratorio';
    case CargoInicial = 'cargo_inicial';
    case IvaCargoInicial = 'iva_cargo_inicial';
    case CargoCalendario = 'cargo_calendario';
    case IvaCargoCalendario = 'iva_cargo_calendario';
    case CargoVencimiento = 'cargo_vencimiento';
    case IvaCargoVencimiento = 'iva_cargo_vencimiento';
    case CargoEvento = 'cargo_evento';
    case IvaCargoEvento = 'iva_cargo_evento';
    case Seguro = 'seguro';
    case IvaSeguro = 'iva_seguro';

    public function esIva(): bool
    {
        return str_starts_with($this->value, 'iva_');
    }

    /** Categoría del IVA que corresponde (null si no causa IVA o ya es IVA). */
    public function iva(): ?self
    {
        return match ($this) {
            self::InteresOrdinario => self::IvaInteresOrdinario,
            self::InteresMoratorio => self::IvaInteresMoratorio,
            self::CargoInicial => self::IvaCargoInicial,
            self::CargoCalendario => self::IvaCargoCalendario,
            self::CargoVencimiento => self::IvaCargoVencimiento,
            self::CargoEvento => self::IvaCargoEvento,
            self::Seguro => self::IvaSeguro,
            default => null,
        };
    }

    /** Tipo del motor por defecto (prelación) cuando el concepto no trae el suyo. */
    public function tipoMotor(): TipoConcepto
    {
        return match ($this) {
            self::Capital => TipoConcepto::Capital,
            self::InteresOrdinario => TipoConcepto::InteresOrdinario,
            self::IvaInteresOrdinario => TipoConcepto::IvaInteresOrdinario,
            self::InteresMoratorio => TipoConcepto::InteresMoratorio,
            self::IvaInteresMoratorio => TipoConcepto::IvaInteresMoratorio,
            self::CargoInicial => TipoConcepto::CargoInicial,
            self::CargoCalendario, self::CargoVencimiento, self::CargoEvento => TipoConcepto::CargoAdicional,
            self::IvaCargoInicial, self::IvaCargoCalendario, self::IvaCargoVencimiento, self::IvaCargoEvento => TipoConcepto::IvaCargo,
            self::Seguro => TipoConcepto::Seguro,
            self::IvaSeguro => TipoConcepto::IvaSeguro,
        };
    }

    /**
     * Categoría de un concepto configurado de la tabla de amortización (cargos/seguros periódicos).
     */
    public static function desdeConceptoTabla(TipoConcepto $tipo): self
    {
        return match ($tipo) {
            TipoConcepto::Seguro => self::Seguro,
            TipoConcepto::IvaSeguro => self::IvaSeguro,
            TipoConcepto::CargoInicial => self::CargoInicial,
            TipoConcepto::IvaComision, TipoConcepto::IvaCargo => self::IvaCargoCalendario,
            default => self::CargoCalendario,
        };
    }

    /**
     * Concepto contable (InstalarCatalogoBase::REGLAS) del evento pago.aplicado / condonacion.aplicada.
     * Cartera vencida usa las cuentas 1.3.0x (sufijo _vencido) para capital, interés, IVA y moratorio.
     * El IVA de cargos/seguros se abona a IVA trasladado cobrado (concepto iva_comision de la plantilla).
     */
    public function conceptoContable(TipoConcepto $tipo, bool $carteraVencida): string
    {
        $base = match ($this) {
            self::Capital => 'capital',
            self::InteresOrdinario => 'interes',
            self::IvaInteresOrdinario => 'iva_interes',
            self::InteresMoratorio => 'moratorio',
            self::IvaInteresMoratorio => 'iva_moratorio',
            self::Seguro => 'seguro',
            self::IvaSeguro, self::IvaCargoInicial, self::IvaCargoCalendario, self::IvaCargoVencimiento, self::IvaCargoEvento => 'iva_comision',
            default => $tipo === TipoConcepto::Comision ? 'comision' : 'cargo',
        };

        if ($carteraVencida && in_array($base, ['capital', 'interes', 'moratorio', 'iva_interes'], true)) {
            return $base.'_vencido';
        }

        return $base;
    }

    /** Grupo para las columnas saldo_* de saldos_credito. */
    public function grupoSaldo(): string
    {
        return match ($this) {
            self::Capital => 'capital',
            self::InteresOrdinario => 'interes',
            self::IvaInteresOrdinario => 'iva_interes',
            self::InteresMoratorio => 'moratorio',
            self::IvaInteresMoratorio => 'iva_moratorio',
            self::Seguro => 'seguros',
            self::IvaSeguro => 'iva_seguros',
            default => $this->esIva() ? 'iva_cargos' : 'cargos',
        };
    }
}
