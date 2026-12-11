<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\Productos\Modelos\ReglaTasa;
use Brick\Math\BigDecimal;
use DateTimeInterface;

/**
 * Detecta reglas de tasa ambiguas: dos reglas de la MISMA prioridad cuyas condiciones
 * pueden cumplirse simultáneamente para alguna solicitud.
 *
 * Dos reglas se traslapan si se traslapan en TODAS las dimensiones:
 *  - rangos (monto, plazo, ciclo, vigencia): inclusivos en ambos extremos, NULL = sin límite;
 *    [a1,a2] y [b1,b2] se traslapan si a1 <= b2 y b1 <= a2.
 *  - listas (frecuencias, segmentos, sucursales): NULL = todas; se traslapan si alguna es NULL
 *    o su intersección no es vacía.
 *
 * Ejemplo: monto 1,000.00–4,999.99 y 5,000.00–20,000.00 con la misma prioridad NO se traslapan;
 * 1,000.00–5,000.00 y 5,000.00–20,000.00 SÍ (5,000.00 cae en ambas).
 *
 * No usa base de datos: la llamada debe hacerse con la versión bloqueada (FOR UPDATE).
 */
final class ValidadorReglasTasa
{
    public function seTraslapan(ReglaTasa $a, ReglaTasa $b): bool
    {
        return $a->prioridad === $b->prioridad
            && self::rangosDecimales($a->monto_minimo, $a->monto_maximo, $b->monto_minimo, $b->monto_maximo)
            && self::rangosEnteros($a->plazo_minimo, $a->plazo_maximo, $b->plazo_minimo, $b->plazo_maximo)
            && self::rangosEnteros($a->ciclo_minimo, $a->ciclo_maximo, $b->ciclo_minimo, $b->ciclo_maximo)
            && self::rangosFechas($a->vigente_desde, $a->vigente_hasta, $b->vigente_desde, $b->vigente_hasta)
            && self::listas($a->frecuencias, $b->frecuencias)
            && self::listas($a->segmentos, $b->segmentos)
            && self::listas($a->sucursales, $b->sucursales);
    }

    /**
     * Errores de traslape de $candidata contra las reglas existentes (excluye a sí misma por id).
     *
     * @param  iterable<ReglaTasa>  $existentes
     * @return list<string>
     */
    public function erroresContra(ReglaTasa $candidata, iterable $existentes): array
    {
        $errores = [];
        foreach ($existentes as $otra) {
            if ($candidata->exists && $otra->id === $candidata->id) {
                continue;
            }
            if ($this->seTraslapan($candidata, $otra)) {
                $errores[] = sprintf(
                    'La regla se traslapa con la regla %s (prioridad %d): ambas aplicarían a la misma solicitud. Cambie la prioridad o separe los rangos.',
                    $otra->nombre ?? $otra->uuid ?? '#'.$otra->id,
                    $otra->prioridad,
                );
            }
        }

        return $errores;
    }

    /**
     * Todos los pares en conflicto de un conjunto de reglas.
     *
     * @param  list<ReglaTasa>  $reglas
     * @return list<string>
     */
    public function erroresConjunto(array $reglas): array
    {
        $errores = [];
        $n = count($reglas);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($this->seTraslapan($reglas[$i], $reglas[$j])) {
                    $errores[] = sprintf(
                        'Las reglas %s y %s tienen la misma prioridad (%d) y condiciones traslapadas.',
                        $reglas[$i]->nombre ?? $reglas[$i]->uuid,
                        $reglas[$j]->nombre ?? $reglas[$j]->uuid,
                        $reglas[$i]->prioridad,
                    );
                }
            }
        }

        return $errores;
    }

    public static function rangosDecimales(?BigDecimal $a1, ?BigDecimal $a2, ?BigDecimal $b1, ?BigDecimal $b2): bool
    {
        return ($a1 === null || $b2 === null || $a1->isLessThanOrEqualTo($b2))
            && ($b1 === null || $a2 === null || $b1->isLessThanOrEqualTo($a2));
    }

    public static function rangosEnteros(?int $a1, ?int $a2, ?int $b1, ?int $b2): bool
    {
        return ($a1 === null || $b2 === null || $a1 <= $b2)
            && ($b1 === null || $a2 === null || $b1 <= $a2);
    }

    public static function rangosFechas(?DateTimeInterface $a1, ?DateTimeInterface $a2, ?DateTimeInterface $b1, ?DateTimeInterface $b2): bool
    {
        $f = fn (?DateTimeInterface $d) => $d?->format('Y-m-d');

        return ($a1 === null || $b2 === null || $f($a1) <= $f($b2))
            && ($b1 === null || $a2 === null || $f($b1) <= $f($a2));
    }

    /**
     * @param  list<string>|null  $a
     * @param  list<string>|null  $b
     */
    public static function listas(?array $a, ?array $b): bool
    {
        return $a === null || $b === null || array_intersect($a, $b) !== [];
    }
}
