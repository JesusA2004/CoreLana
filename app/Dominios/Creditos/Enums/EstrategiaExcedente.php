<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Enums;

/**
 * Qué hacer con lo que sobra de un pago después de cubrir lo exigible (cuotas vencidas o que
 * vencen en la fecha valor):
 *  - pago_adelantado (por defecto): se aplica a las cuotas futuras en orden de prelación
 *    (detalle es_pago_adelantado = true; columna «Pago adelantado» de Lendus).
 *  - abono_capital_reduce_plazo / abono_capital_reduce_cuota: abono anticipado a capital con
 *    recálculo del calendario (Motor: CalculadoraPrepago) → nueva versión de condiciones y calendario.
 *  - saldo_a_favor: queda como saldo a favor del cliente (columna «Excedente»).
 */
enum EstrategiaExcedente: string
{
    case PagoAdelantado = 'pago_adelantado';
    case AbonoCapitalReducePlazo = 'abono_capital_reduce_plazo';
    case AbonoCapitalReduceCuota = 'abono_capital_reduce_cuota';
    case SaldoAFavor = 'saldo_a_favor';

    public function esAbonoCapital(): bool
    {
        return $this === self::AbonoCapitalReducePlazo || $this === self::AbonoCapitalReduceCuota;
    }
}
