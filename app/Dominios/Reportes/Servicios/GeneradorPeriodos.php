<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\ConfiguracionCalendario;
use App\Dominios\Reportes\Enums\TipoCalendarioReporte;
use Carbon\CarbonImmutable;

/**
 * Cálculo puro (sin BD) de los periodos de un calendario para un año (docs/cortes.md §1).
 *
 * Mes operativo de 4 semanas:
 *  - inicio(Y) = día `dia_inicio_semana` más cercano a la fecha ancla (mes/día) del año Y
 *    (a lo más 3 días antes o después).
 *  - fin(Y) = inicio(Y+1) − 1 día → el año tiene 52 o 53 semanas.
 *  - 13 periodos de 4 semanas; si hay 53 semanas, el periodo `periodo_semana_extra` dura 5 semanas.
 *  Ejemplo (ancla 5-ene, lunes): 2026 = 2026-01-05 … 2027-01-03 (52 semanas, P13 = 7-dic … 3-ene);
 *  2028 = 2028-01-03 … 2029-01-07 (53 semanas, P13 = 2028-12-04 … 2029-01-07).
 */
final class GeneradorPeriodos
{
    /**
     * @return list<array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}>
     */
    public function generar(ConfiguracionCalendario $c, int $anio): array
    {
        return match ($c->tipo) {
            TipoCalendarioReporte::MesNatural => $this->mesesNaturales($c, $anio),
            TipoCalendarioReporte::MesOperativo4Semanas => $this->mesesOperativos($c, $anio),
            TipoCalendarioReporte::Semanal => $this->semanas($c, $anio),
            TipoCalendarioReporte::Quincenal => $this->quincenas($c, $anio),
        };
    }

    public function inicioAnioOperativo(ConfiguracionCalendario $c, int $anio): CarbonImmutable
    {
        $ancla = CarbonImmutable::create($anio, $c->mesAncla, $c->diaAncla);
        $diferencia = ($ancla->dayOfWeekIso - $c->diaInicioSemana + 7) % 7; // días desde el inicio de semana previo

        return $diferencia <= 3 ? $ancla->subDays($diferencia) : $ancla->addDays(7 - $diferencia);
    }

    /**
     * @return list<array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}>
     */
    private function mesesOperativos(ConfiguracionCalendario $c, int $anio): array
    {
        $inicio = $this->inicioAnioOperativo($c, $anio);
        $siguiente = $this->inicioAnioOperativo($c, $anio + 1);
        $semanasAnio = intdiv((int) $inicio->diffInDays($siguiente), 7);
        $periodos = [];
        $desde = $inicio;
        for ($n = 1; $n <= 13; $n++) {
            $semanas = ($semanasAnio === 53 && $n === $c->periodoSemanaExtra) ? 5 : 4;
            $hasta = $desde->addDays($semanas * 7 - 1);
            $periodos[] = $this->periodo($c, $anio, $n, $desde, $hasta, $semanas);
            $desde = $hasta->addDay();
        }

        return $periodos;
    }

    /**
     * @return list<array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}>
     */
    private function mesesNaturales(ConfiguracionCalendario $c, int $anio): array
    {
        $periodos = [];
        for ($mes = 1; $mes <= 12; $mes++) {
            $desde = CarbonImmutable::create($anio, $mes, 1);
            $periodos[] = $this->periodo($c, $anio, $mes, $desde, $desde->endOfMonth()->startOfDay(), null);
        }

        return $periodos;
    }

    /**
     * @return list<array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}>
     */
    private function quincenas(ConfiguracionCalendario $c, int $anio): array
    {
        $periodos = [];
        for ($mes = 1; $mes <= 12; $mes++) {
            $inicio = CarbonImmutable::create($anio, $mes, 1);
            $periodos[] = $this->periodo($c, $anio, $mes * 2 - 1, $inicio, $inicio->setDay(15), null);
            $periodos[] = $this->periodo($c, $anio, $mes * 2, $inicio->setDay(16), $inicio->endOfMonth()->startOfDay(), null);
        }

        return $periodos;
    }

    /**
     * Semanas que inician en `dia_inicio_semana`; la semana pertenece al año de su cuarto día.
     *
     * @return list<array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}>
     */
    private function semanas(ConfiguracionCalendario $c, int $anio): array
    {
        $enero4 = CarbonImmutable::create($anio, 1, 4);
        $desde = $enero4->subDays(($enero4->dayOfWeekIso - $c->diaInicioSemana + 7) % 7); // semana que contiene el 4-ene
        $periodos = [];
        $n = 1;
        while ($desde->addDays(3)->year === $anio) {
            $periodos[] = $this->periodo($c, $anio, $n++, $desde, $desde->addDays(6), 1);
            $desde = $desde->addDays(7);
        }

        return $periodos;
    }

    /**
     * @return array{anio: int, numero: int, clave: string, nombre: string, desde: string, hasta: string, semanas: int|null}
     */
    private function periodo(ConfiguracionCalendario $c, int $anio, int $numero, CarbonImmutable $desde, CarbonImmutable $hasta, ?int $semanas): array
    {
        $clave = sprintf('%s%02d-%d', $c->tipo->prefijo(), $numero, $anio);

        return [
            'anio' => $anio,
            'numero' => $numero,
            'clave' => $clave,
            'nombre' => $c->nombres[$numero] ?? $clave,
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'semanas' => $semanas,
        ];
    }
}
