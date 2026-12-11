<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Periodicidad de pago.
 */
enum Frecuencia: string
{
    case Diaria = 'diaria';
    case Semanal = 'semanal';
    case Catorcenal = 'catorcenal';
    case Quincenal = 'quincenal';
    case Mensual = 'mensual';
    case Bimestral = 'bimestral';
    case Trimestral = 'trimestral';
    case Semestral = 'semestral';
    case Anual = 'anual';

    /**
     * Periodos por año usados para convertir la tasa anual nominal a tasa periódica
     * cuando la convención no es por días reales.
     */
    public function periodosPorAnio(): int
    {
        return match ($this) {
            self::Diaria => 360,
            self::Semanal => 52,
            self::Catorcenal => 26,
            self::Quincenal => 24,
            self::Mensual => 12,
            self::Bimestral => 6,
            self::Trimestral => 4,
            self::Semestral => 2,
            self::Anual => 1,
        };
    }
}
