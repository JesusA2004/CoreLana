<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Contratos\CalendarioHabil;
use DateTimeImmutable;

/**
 * Calendario hábil en memoria: días de la semana inhábiles (ISO-8601: 1 = lunes … 7 = domingo)
 * más una lista de fechas inhábiles (feriados) en formato Y-m-d.
 */
final readonly class CalendarioHabilEnMemoria implements CalendarioHabil
{
    /** @var array<string, true> */
    private array $inhabiles;

    /**
     * @param  list<string>  $fechasInhabiles  fechas Y-m-d
     * @param  list<int>  $diasSemanaInhabiles  1..7 (ISO)
     */
    public function __construct(array $fechasInhabiles = [], private array $diasSemanaInhabiles = [6, 7])
    {
        $mapa = [];
        foreach ($fechasInhabiles as $fecha) {
            $mapa[Fechas::texto(Fechas::de($fecha))] = true;
        }
        $this->inhabiles = $mapa;
    }

    /**
     * Calendario en el que todos los días son hábiles.
     */
    public static function todosHabiles(): self
    {
        return new self([], []);
    }

    public function esHabil(DateTimeImmutable $fecha): bool
    {
        if (in_array((int) $fecha->format('N'), $this->diasSemanaInhabiles, true)) {
            return false;
        }

        return ! isset($this->inhabiles[$fecha->format('Y-m-d')]);
    }
}
