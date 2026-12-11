<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Convención de conteo de días para intereses.
 */
enum ConvencionDias: string
{
    /** Tasa periódica = tasa anual / periodos por año (sin contar días reales). */
    case Periodica = 'periodica';

    /** 30/360: meses de 30 días, año de 360. */
    case Treinta360 = '30_360';

    /** Días reales / 360 (común en México para créditos comerciales). */
    case Real360 = 'real_360';

    /** Días reales / 365. */
    case Real365 = 'real_365';

    /** Días reales / días reales del año (366 en bisiesto). */
    case RealReal = 'real_real';
}
