<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Estrategia de recorrido de la prelación de pagos.
 */
enum EstrategiaPrelacion: string
{
    /** Cuota más antigua primero; dentro de cada cuota, conceptos en el orden configurado. */
    case PorCuota = 'por_cuota';

    /** Concepto primero (orden configurado); dentro de cada concepto, cuota más antigua primero. */
    case PorConcepto = 'por_concepto';
}
