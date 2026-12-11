<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Enums;

use App\Dominios\Caja\Enums\MedioCaja;

/**
 * Tipos de medio de pago. Tarjeta: SOLO referencia de la terminal externa (autorización); nunca se
 * almacenan datos de tarjeta. Corresponsal (OXXO, etc.): solo folio/referencia.
 */
enum TipoMedioPago: string
{
    case Efectivo = 'efectivo';
    case TransferenciaSpei = 'transferencia_spei';
    case DepositoReferenciado = 'deposito_referenciado';
    case TarjetaTerminal = 'tarjeta_terminal';
    case DescuentoNomina = 'descuento_nomina';
    case Corresponsal = 'corresponsal';
    case App = 'app';

    /** Medio del movimiento de caja cuando el pago se cobra en caja. */
    public function medioCaja(): MedioCaja
    {
        return match ($this) {
            self::Efectivo => MedioCaja::Efectivo,
            self::TarjetaTerminal => MedioCaja::Tarjeta,
            self::TransferenciaSpei => MedioCaja::Transferencia,
            self::DepositoReferenciado => MedioCaja::Deposito,
            default => MedioCaja::Otro,
        };
    }

    public function esBancario(): bool
    {
        return in_array($this, [self::TransferenciaSpei, self::DepositoReferenciado, self::DescuentoNomina, self::Corresponsal, self::App], true);
    }
}
