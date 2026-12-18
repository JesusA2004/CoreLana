<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Clase de transacción de una aplicación (columna «Transacción» de Lendus): PAGO = dinero real,
 * DESCUENTO = descuento por refinanciamiento (Desembolsos), CONDONACION, AJUSTE, BONIFICACION,
 * CASTIGO, REVERSO y SALDO_FAVOR (aplicación de un saldo a favor previo). La recuperación cuenta solo PAGO y DESCUENTO (docs/analisis-lendus-reportes.md D.2).
 */
enum ClaseTransaccion: string
{
    case Pago = 'PAGO';
    case Descuento = 'DESCUENTO';
    case Condonacion = 'CONDONACION';
    case Ajuste = 'AJUSTE';
    case Bonificacion = 'BONIFICACION';
    case Castigo = 'CASTIGO';
    case Reverso = 'REVERSO';
    /** Aplicación de saldo a favor ya recibido (no cuenta como recuperación: el dinero ya contó como PAGO). */
    case SaldoAFavor = 'SALDO_FAVOR';
    /** Saldo inicial de un crédito migrado desde el sistema anterior (no es dinero: no cuenta como pago ni recuperación). */
    case Migracion = 'MIGRACION';

    /** Clases admitidas por aplicarPago (afectan «pagado»). */
    public function aplicaComoPago(): bool
    {
        return $this === self::Pago || $this === self::Descuento;
    }

    public function cuentaEnRecuperacion(): bool
    {
        return $this === self::Pago || $this === self::Descuento;
    }
}
