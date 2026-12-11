<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Clase de transacción de una aplicación (columna «Transacción» de Lendus): PAGO = dinero real,
 * DESCUENTO = descuento por refinanciamiento (Desembolsos), CONDONACION, AJUSTE, BONIFICACION,
 * CASTIGO, REVERSO. La recuperación cuenta solo PAGO y DESCUENTO (docs/analisis-lendus-reportes.md D.2).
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
