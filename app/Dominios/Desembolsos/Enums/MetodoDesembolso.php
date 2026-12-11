<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Enums;

/** Método de desembolso («Método de desembolso» Lendus). */
enum MetodoDesembolso: string
{
    case EfectivoCaja = 'efectivo_caja';
    case TransferenciaSpei = 'transferencia_spei';
    case Cheque = 'cheque';
    case OrdenPagoCorresponsal = 'orden_pago_corresponsal';

    public function etiquetaLendus(): string
    {
        return match ($this) {
            self::EfectivoCaja => 'EFECTIVO',
            self::TransferenciaSpei => 'TRANSFERENCIA',
            self::Cheque => 'CHEQUE',
            self::OrdenPagoCorresponsal => 'ORDEN DE PAGO',
        };
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::EfectivoCaja => 'Efectivo en caja',
            self::TransferenciaSpei => 'Transferencia SPEI',
            self::Cheque => 'Cheque',
            self::OrdenPagoCorresponsal => 'Orden de pago en corresponsal',
        };
    }

    /** Requiere una cuenta bancaria de la empresa como medio. */
    public function usaBanco(): bool
    {
        return $this !== self::EfectivoCaja;
    }
}
