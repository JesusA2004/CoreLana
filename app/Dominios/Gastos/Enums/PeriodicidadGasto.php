<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

use Carbon\CarbonImmutable;

/**
 * Periodicidad de las plantillas de gasto recurrente. Cada periodo tiene una clave estable
 * (llave de idempotencia junto con la plantilla) y una fecha programada.
 */
enum PeriodicidadGasto: string
{
    case Semanal = 'semanal';
    case Quincenal = 'quincenal';
    case Mensual = 'mensual';
    case Bimestral = 'bimestral';
    case Trimestral = 'trimestral';
    case Semestral = 'semestral';
    case Anual = 'anual';

    /** Meses entre periodos (0 = semanal/quincenal). */
    private function meses(): int
    {
        return match ($this) {
            self::Mensual => 1,
            self::Bimestral => 2,
            self::Trimestral => 3,
            self::Semestral => 6,
            self::Anual => 12,
            default => 0,
        };
    }

    /**
     * Periodos (clave => fecha programada) con fecha en [desde, hasta], en orden.
     *
     * @return array<string, CarbonImmutable>
     */
    public function periodos(CarbonImmutable $desde, CarbonImmutable $hasta, int $dia, int $maximo = 60): array
    {
        $resultado = [];
        $desde = $desde->startOfDay();
        $hasta = $hasta->startOfDay();

        if ($this === self::Semanal) {
            $fecha = $desde->startOfWeek()->addDays(max(1, min(7, $dia)) - 1);
            if ($fecha->lessThan($desde)) {
                $fecha = $fecha->addWeek();
            }
            while ($fecha->lessThanOrEqualTo($hasta) && count($resultado) < $maximo) {
                $resultado[$fecha->format('o-\WW')] = $fecha;
                $fecha = $fecha->addWeek();
            }

            return $resultado;
        }

        if ($this === self::Quincenal) {
            $mes = $desde->startOfMonth();
            while ($mes->lessThanOrEqualTo($hasta) && count($resultado) < $maximo) {
                foreach ([1 => $mes->day(min($dia, 15)), 2 => $mes->day(min($dia + 15, $mes->daysInMonth))] as $q => $fecha) {
                    if ($fecha->betweenIncluded($desde, $hasta) && count($resultado) < $maximo) {
                        $resultado[$mes->format('Y-m').'-Q'.$q] = $fecha;
                    }
                }
                $mes = $mes->addMonthNoOverflow();
            }

            return $resultado;
        }

        $paso = $this->meses();
        // Periodos alineados al mes de inicio de vigencia (p. ej. trimestral desde marzo: mar, jun, sep, dic).
        $mes = $desde->startOfMonth();
        while ($mes->lessThanOrEqualTo($hasta) && count($resultado) < $maximo) {
            $fecha = $mes->day(min($dia, $mes->daysInMonth));
            if ($fecha->betweenIncluded($desde, $hasta)) {
                $resultado[$mes->format('Y-m')] = $fecha;
            }
            $mes = $mes->addMonthsNoOverflow($paso);
        }

        return $resultado;
    }
}
