<?php

namespace App\Dominios\MotorFinanciero\Enums;

enum PeriodicidadConcepto: string
{
    /** Se causa una sola vez al desembolso (comisión por apertura, cargo inicial). */
    case AlDesembolso = 'al_desembolso';

    /** Se causa en cada cuota (cargo periódico, seguro por periodo). */
    case PorCuota = 'por_cuota';
}
