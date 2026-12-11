<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\MotorFinanciero\Contratos\CalendarioHabil;
use App\Dominios\Productos\Modelos\CalendarioOperativo;
use App\Dominios\Productos\Modelos\DiaInhabil;
use DateTimeImmutable;

/**
 * Implementación del contrato del motor CalendarioHabil sobre un calendario operativo:
 * inhábil = día de descanso semanal (ISO 1..7) o fecha registrada en dias_inhabiles.
 *
 * Carga perezosa por año (una consulta por año consultado) para que generar una tabla
 * de N cuotas no haga N consultas. Instancia de vida corta (una simulación/originación).
 */
final class CalendarioHabilOperativo implements CalendarioHabil
{
    /** @var array<int, array<string, true>> año => [Y-m-d => true] */
    private array $inhabilesPorAnio = [];

    public function __construct(private readonly CalendarioOperativo $calendario) {}

    public function esHabil(DateTimeImmutable $fecha): bool
    {
        if (in_array((int) $fecha->format('N'), $this->calendario->dias_descanso, true)) {
            return false;
        }

        $anio = (int) $fecha->format('Y');
        if (! isset($this->inhabilesPorAnio[$anio])) {
            $fechas = [];
            $dias = DiaInhabil::query()
                ->where('calendario_operativo_id', $this->calendario->id)
                ->whereBetween('fecha', ["{$anio}-01-01", "{$anio}-12-31"])
                ->get(['fecha']);
            foreach ($dias as $dia) {
                $fechas[$dia->fecha->format('Y-m-d')] = true;
            }
            $this->inhabilesPorAnio[$anio] = $fechas;
        }

        return ! isset($this->inhabilesPorAnio[$anio][$fecha->format('Y-m-d')]);
    }
}
