<?php

namespace App\Dominios\Originacion\Enums;

/**
 * aprobada = sin incumplimientos; observada = incumplimiento exceptuable (requiere excepción
 * autorizada antes de aprobar); rechazada = impide continuar.
 */
enum ResultadoVerificacion: string
{
    case Aprobada = 'aprobada';
    case Observada = 'observada';
    case Rechazada = 'rechazada';
}
