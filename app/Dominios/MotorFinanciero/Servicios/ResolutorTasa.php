<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\ContextoTasa;
use App\Dominios\MotorFinanciero\Datos\ReglaTasa;
use App\Dominios\MotorFinanciero\Excepciones\ReglaTasaNoEncontrada;

/**
 * Resuelve la tasa aplicable a partir de reglas condicionales (función pura).
 * El dominio Productos guarda las reglas; Créditos guarda la regla aplicada.
 */
final class ResolutorTasa
{
    /**
     * @param  list<ReglaTasa>  $reglas
     *
     * @throws ReglaTasaNoEncontrada
     */
    public function resolver(array $reglas, ContextoTasa $contexto): ReglaTasa
    {
        $candidatas = $this->candidatas($reglas, $contexto);
        if ($candidatas === []) {
            throw new ReglaTasaNoEncontrada(sprintf(
                'Ninguna regla de tasa aplica a: monto %s, plazo %d, frecuencia %s, ciclo %s, segmento %s, sucursal %s, fecha %s.',
                (string) $contexto->monto,
                $contexto->plazo,
                $contexto->frecuencia->value,
                $contexto->ciclo === null ? '—' : (string) $contexto->ciclo,
                $contexto->segmento ?? '—',
                $contexto->sucursal === null ? '—' : (string) $contexto->sucursal,
                Fechas::texto($contexto->fecha),
            ));
        }

        return $candidatas[0];
    }

    /**
     * Reglas que cumplen, ordenadas por prioridad ascendente y luego id ascendente.
     *
     * @param  list<ReglaTasa>  $reglas
     * @return list<ReglaTasa>
     */
    public function candidatas(array $reglas, ContextoTasa $contexto): array
    {
        $aplican = array_values(array_filter($reglas, fn (ReglaTasa $r): bool => $this->cumple($r, $contexto)));

        usort($aplican, function (ReglaTasa $a, ReglaTasa $b): int {
            if ($a->prioridad !== $b->prioridad) {
                return $a->prioridad <=> $b->prioridad;
            }
            if (is_int($a->id) && is_int($b->id)) {
                return $a->id <=> $b->id;
            }
            if (is_int($a->id) !== is_int($b->id)) {
                return is_int($a->id) ? -1 : 1; // ids enteros antes que ids texto
            }

            return strcmp((string) $a->id, (string) $b->id);
        });

        return $aplican;
    }

    public function cumple(ReglaTasa $r, ContextoTasa $c): bool
    {
        if ($r->montoMinimo !== null && $c->monto->isLessThan($r->montoMinimo)) {
            return false;
        }
        if ($r->montoMaximo !== null && $c->monto->isGreaterThan($r->montoMaximo)) {
            return false;
        }
        if ($r->plazoMinimo !== null && $c->plazo < $r->plazoMinimo) {
            return false;
        }
        if ($r->plazoMaximo !== null && $c->plazo > $r->plazoMaximo) {
            return false;
        }
        if ($r->frecuencias !== null && ! in_array($c->frecuencia, $r->frecuencias, true)) {
            return false;
        }
        if ($r->cicloMinimo !== null && ($c->ciclo === null || $c->ciclo < $r->cicloMinimo)) {
            return false;
        }
        if ($r->cicloMaximo !== null && ($c->ciclo === null || $c->ciclo > $r->cicloMaximo)) {
            return false;
        }
        if ($r->segmentos !== null && ($c->segmento === null || ! in_array($c->segmento, $r->segmentos, true))) {
            return false;
        }
        if ($r->sucursales !== null && ($c->sucursal === null || ! in_array((string) $c->sucursal, array_map('strval', $r->sucursales), true))) {
            return false;
        }
        if ($r->vigenteDesde !== null && $c->fecha < $r->vigenteDesde) {
            return false;
        }
        if ($r->vigenteHasta !== null && $c->fecha > $r->vigenteHasta) {
            return false;
        }

        return true;
    }
}
