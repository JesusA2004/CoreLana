<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Modelos\Ruta;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * ¿Un instante cae dentro del horario de operación (horarios_operacion, Organización) de la ruta?
 *
 * Precedencia: si el nodo de la ruta tiene horarios activos se usan esos; si no, los de la sucursal.
 * Cada horario trae su zona horaria: el instante se convierte a esa zona antes de comparar día ISO y
 * hora. Sin ningún horario configurado se NIEGA (sin rastreo fuera de jornada laboral), salvo que la
 * empresa configure rutas.rastreo.permitir_sin_horario = true.
 */
final class ServicioHorarioRastreo
{
    /** @var array<int, list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}>> */
    private array $memoria = [];

    public function __construct(private readonly ConfiguracionRutas $config) {}

    public function permitido(Ruta $ruta, DateTimeInterface $instante): bool
    {
        $horarios = $this->horarios($ruta);

        if ($horarios === []) {
            return $this->config->booleano($ruta->empresa_id, 'rutas.rastreo.permitir_sin_horario');
        }

        $margen = max(0, $this->config->entero($ruta->empresa_id, 'rutas.rastreo.minutos_margen_horario')) * 60;

        foreach ($horarios as $h) {
            // Un horario no cruza la medianoche (CHECK cierre > apertura en horarios_operacion).
            $local = CarbonImmutable::instance($instante)->setTimezone($h->zona_horaria);

            if ($local->dayOfWeekIso !== (int) $h->dia_semana) {
                continue;
            }

            $apertura = $local->setTimeFromTimeString($h->apertura)->subSeconds($margen);
            $cierre = $local->setTimeFromTimeString($h->cierre)->addSeconds($margen);

            if ($local->greaterThanOrEqualTo($apertura) && $local->lessThanOrEqualTo($cierre)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}>
     */
    private function horarios(Ruta $ruta): array
    {
        if (array_key_exists($ruta->id, $this->memoria)) {
            return $this->memoria[$ruta->id];
        }

        $base = fn () => DB::table('horarios_operacion')->where('empresa_id', $ruta->empresa_id)->where('activo', true);
        $columnas = ['dia_semana', 'apertura', 'cierre', 'zona_horaria'];

        $filas = $ruta->nodo_id !== null ? $base()->where('nodo_operativo_id', $ruta->nodo_id)->get($columnas)->all() : [];

        if ($filas === []) {
            $filas = $base()->where('sucursal_id', $ruta->sucursal_id)->get($columnas)->all();
        }

        /** @var list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}> $filas */
        return $this->memoria[$ruta->id] = $filas;
    }
}
