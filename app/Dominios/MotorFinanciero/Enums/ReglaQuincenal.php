<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Cómo se generan las fechas de la frecuencia quincenal.
 */
enum ReglaQuincenal: string
{
    /** Vencimientos los días 15 y último de cada mes (alternados). */
    case DiaQuinceYFinDeMes = 'dia_15_y_fin_de_mes';

    /** Vencimientos cada 15 días naturales a partir del primer pago. */
    case CadaQuinceDias = 'cada_15_dias';
}
