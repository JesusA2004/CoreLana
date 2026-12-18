<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Modelos\Ruta;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ¿Un instante cae dentro de la ventana de jornada en la que se permite rastrear?
 *
 * Fuentes, en orden de precedencia:
 *  1. `horario_operacion`: horarios activos del nodo de la ruta, o si no tiene, de su sucursal
 *     (horarios_operacion, Organización). Cada horario trae su zona horaria; el instante se convierte
 *     a esa zona antes de comparar día ISO y hora. Un turno nocturno se configura como dos renglones
 *     consecutivos (lun 22:00–23:59 + mar 00:00–06:00).
 *  2. `empresa`: ventana diaria rutas.rastreo.ventana_inicio / ventana_fin (HH:MM, zona de la
 *     empresa); inicio > fin cruza la medianoche (22:00–06:00).
 *  3. `sin_restriccion` si la empresa configura rutas.rastreo.permitir_sin_horario = true;
 *     si no, `sin_horario`: se NIEGA (sin rastreo fuera de jornada laboral).
 *
 * resumen() es lo que recibe la app: si la ventana está activa y los próximos instantes de apertura
 * y cierre (ISO-8601 con zona), para que pause el envío en lugar de transmitir para ser rechazada.
 */
final class ServicioHorarioRastreo
{
    private const HORA = '/^([01]\d|2[0-3]):([0-5]\d)$/';

    /** @var array<int, list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}>> */
    private array $memoria = [];

    public function __construct(private readonly ConfiguracionRutas $config) {}

    public function permitido(Ruta $ruta, DateTimeInterface $instante): bool
    {
        $horarios = $this->horarios($ruta);

        if ($horarios !== []) {
            return $this->tramoQueContiene($ruta, $horarios, CarbonImmutable::instance($instante)) !== null;
        }

        $ventana = $this->ventanaEmpresa($ruta->empresa_id);

        if ($ventana !== null) {
            return $this->dentroDeVentana($ventana, CarbonImmutable::instance($instante));
        }

        return $this->config->booleano($ruta->empresa_id, 'rutas.rastreo.permitir_sin_horario');
    }

    /**
     * @return array{fuente: string, activa_ahora: bool, zona: string, proximo_inicio_en: string|null, proximo_fin_en: string|null}
     */
    public function resumen(Ruta $ruta, ?CarbonImmutable $ahora = null): array
    {
        $ahora ??= CarbonImmutable::now();
        $horarios = $this->horarios($ruta);
        $zonaEmpresa = $this->zonaEmpresa($ruta->empresa_id);

        if ($horarios !== []) {
            $tramos = $this->tramos($ruta, $horarios, $ahora->subDay(), 9);
            $actual = null;
            $siguiente = null;

            foreach ($tramos as [$inicio, $fin]) {
                if ($actual === null && $ahora->greaterThanOrEqualTo($inicio) && $ahora->lessThanOrEqualTo($fin)) {
                    $actual = [$inicio, $fin];
                }

                if ($siguiente === null && $inicio->greaterThan($ahora)) {
                    $siguiente = [$inicio, $fin];
                }
            }

            return [
                'fuente' => 'horario_operacion',
                'activa_ahora' => $actual !== null,
                'zona' => $horarios[0]->zona_horaria,
                'proximo_inicio_en' => $siguiente === null ? null : $siguiente[0]->toIso8601String(),
                'proximo_fin_en' => $actual !== null ? $actual[1]->toIso8601String() : ($siguiente === null ? null : $siguiente[1]->toIso8601String()),
            ];
        }

        $ventana = $this->ventanaEmpresa($ruta->empresa_id);

        if ($ventana !== null) {
            return [
                'fuente' => 'empresa',
                'activa_ahora' => $this->dentroDeVentana($ventana, $ahora),
                'zona' => $ventana['zona'],
                'proximo_inicio_en' => $this->proximo($ventana['inicio'], $ventana['zona'], $ahora)->toIso8601String(),
                'proximo_fin_en' => $this->proximo($ventana['fin'], $ventana['zona'], $ahora)->toIso8601String(),
            ];
        }

        $libre = $this->config->booleano($ruta->empresa_id, 'rutas.rastreo.permitir_sin_horario');

        return [
            'fuente' => $libre ? 'sin_restriccion' : 'sin_horario',
            'activa_ahora' => $libre,
            'zona' => $zonaEmpresa,
            'proximo_inicio_en' => null,
            'proximo_fin_en' => null,
        ];
    }

    /**
     * @param  list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}>  $horarios
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function tramoQueContiene(Ruta $ruta, array $horarios, CarbonImmutable $instante): ?array
    {
        foreach ($this->tramos($ruta, $horarios, $instante->subDay(), 3) as $tramo) {
            if ($instante->greaterThanOrEqualTo($tramo[0]) && $instante->lessThanOrEqualTo($tramo[1])) {
                return $tramo;
            }
        }

        return null;
    }

    /**
     * Tramos concretos [apertura − margen, cierre + margen] de los días locales a partir de $desde.
     *
     * @param  list<object{dia_semana:int, apertura:string, cierre:string, zona_horaria:string}>  $horarios
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function tramos(Ruta $ruta, array $horarios, CarbonImmutable $desde, int $dias): array
    {
        $margen = max(0, $this->config->entero($ruta->empresa_id, 'rutas.rastreo.minutos_margen_horario')) * 60;
        $tramos = [];

        foreach ($horarios as $h) {
            $base = $desde->setTimezone($h->zona_horaria)->startOfDay();

            for ($d = 0; $d < $dias; $d++) {
                $dia = $base->addDays($d);

                if ($dia->dayOfWeekIso !== (int) $h->dia_semana) {
                    continue;
                }

                $tramos[] = [$dia->setTimeFromTimeString($h->apertura)->subSeconds($margen), $dia->setTimeFromTimeString($h->cierre)->addSeconds($margen)];
            }
        }

        usort($tramos, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return $tramos;
    }

    /**
     * @return array{inicio: string, fin: string, zona: string}|null
     */
    private function ventanaEmpresa(int $empresaId): ?array
    {
        $inicio = $this->hora($this->config->texto($empresaId, 'rutas.rastreo.ventana_inicio'));
        $fin = $this->hora($this->config->texto($empresaId, 'rutas.rastreo.ventana_fin'));

        if ($inicio === null || $fin === null || $inicio === $fin) {
            return null;
        }

        return ['inicio' => $inicio, 'fin' => $fin, 'zona' => $this->zonaEmpresa($empresaId)];
    }

    /**
     * @param  array{inicio: string, fin: string, zona: string}  $ventana
     */
    private function dentroDeVentana(array $ventana, CarbonImmutable $instante): bool
    {
        $local = $instante->setTimezone($ventana['zona']);
        $m = $local->hour * 60 + $local->minute;
        $ini = self::minutos($ventana['inicio']);
        $fin = self::minutos($ventana['fin']);

        return $ini < $fin ? ($m >= $ini && $m < $fin) : ($m >= $ini || $m < $fin);
    }

    private function proximo(string $hora, string $zona, CarbonImmutable $ahora): CarbonImmutable
    {
        $local = $ahora->setTimezone($zona);
        [$h, $m] = array_map('intval', explode(':', $hora));
        $candidato = $local->setTime($h, $m);

        return $candidato->greaterThan($local) ? $candidato : $candidato->addDay()->setTime($h, $m);
    }

    private function hora(string $valor): ?string
    {
        $valor = trim($valor);

        if (preg_match('/^\d:\d{2}$/', $valor) === 1) {
            $valor = '0'.$valor;
        }

        return preg_match(self::HORA, $valor) === 1 ? $valor : null;
    }

    private static function minutos(string $hora): int
    {
        [$h, $m] = array_map('intval', explode(':', $hora));

        return $h * 60 + $m;
    }

    private function zonaEmpresa(int $empresaId): string
    {
        $zona = (string) DB::table('empresas')->where('id', $empresaId)->value('zona_horaria');

        try {
            new DateTimeZone($zona);

            return $zona;
        } catch (Throwable) {
            return (string) config('app.timezone');
        }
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
