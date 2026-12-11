<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/**
 * Medio con el que se paga el gasto. efectivo_caja sale de la caja PROPIA de quien paga
 * (ServicioCaja::cajaOperativaDe); los demás afectan una cuenta bancaria y se concilian con Tesorería.
 */
enum MedioPagoGasto: string
{
    case EfectivoCaja = 'efectivo_caja';
    case Transferencia = 'transferencia';
    case Cheque = 'cheque';
    case TarjetaEmpresa = 'tarjeta_empresa';

    public function esEfectivo(): bool
    {
        return $this === self::EfectivoCaja;
    }

    public function esBancario(): bool
    {
        return ! $this->esEfectivo();
    }
}
