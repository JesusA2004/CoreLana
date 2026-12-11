<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

use App\Dominios\Reportes\Enums\TipoCalendarioReporte;
use App\Dominios\Reportes\Modelos\CalendarioReporte;
use InvalidArgumentException;

/** Parámetros de un calendario de reporte (persistido o para vista previa). */
final readonly class ConfiguracionCalendario
{
    /**
     * @param  array<int|string, string>  $nombres  nombre manual por número de periodo
     */
    public function __construct(
        public TipoCalendarioReporte $tipo,
        public int $diaInicioSemana = 1,
        public int $mesAncla = 1,
        public int $diaAncla = 1,
        public int $periodoSemanaExtra = 13,
        public array $nombres = [],
    ) {
        if ($diaInicioSemana < 1 || $diaInicioSemana > 7 || $periodoSemanaExtra < 1 || $periodoSemanaExtra > 13
            || ! checkdate($mesAncla, $diaAncla, 2024)) {
            throw new InvalidArgumentException('Configuración de calendario inválida.');
        }
    }

    public static function desdeModelo(CalendarioReporte $calendario): self
    {
        return new self(
            $calendario->tipo,
            $calendario->dia_inicio_semana,
            $calendario->fecha_ancla !== null ? $calendario->fecha_ancla->month : 1,
            $calendario->fecha_ancla !== null ? $calendario->fecha_ancla->day : 1,
            $calendario->periodo_semana_extra,
            $calendario->nombres_periodos ?? [],
        );
    }
}
