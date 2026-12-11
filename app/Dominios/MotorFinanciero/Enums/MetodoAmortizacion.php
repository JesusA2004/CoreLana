<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Métodos de amortización soportados. La metodología exacta de cada uno está
 * documentada en docs/motor-financiero.md y debe validarla un especialista financiero
 * antes de usarse en producción con un producto real.
 */
enum MetodoAmortizacion: string
{
    /** Cuota nivelada (sistema francés): pago periódico constante de capital + interés sobre saldo insoluto. */
    case CuotaNivelada = 'cuota_nivelada';

    /** Capital constante (sistema alemán): capital fijo por periodo, interés decreciente sobre saldo insoluto. */
    case CapitalConstante = 'capital_constante';

    /** Interés global (flat): interés calculado sobre el monto original y repartido en partes iguales; común en microcrédito. */
    case InteresGlobal = 'interes_global';

    /** Pago único al vencimiento (bullet): intereses periódicos o al final y capital al vencimiento. */
    case AlVencimiento = 'al_vencimiento';

    public function etiqueta(): string
    {
        return match ($this) {
            self::CuotaNivelada => 'Cuota nivelada (francés)',
            self::CapitalConstante => 'Capital constante (alemán)',
            self::InteresGlobal => 'Interés global (flat)',
            self::AlVencimiento => 'Pago al vencimiento',
        };
    }
}
