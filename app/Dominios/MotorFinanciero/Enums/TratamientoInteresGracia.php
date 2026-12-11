<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Qué ocurre con el interés no pagado durante una gracia de capital e interés.
 */
enum TratamientoInteresGracia: string
{
    /** Se suma al saldo insoluto al cierre de cada periodo de gracia (genera interés). */
    case Capitalizar = 'capitalizar';

    /** Se acumula (sin generar interés) y se cobra en la primera cuota posterior a la gracia. */
    case Diferir = 'diferir';
}
