<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Datos\ResultadoReglas;
use App\Dominios\Originacion\Enums\DecisionSugerida;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use Brick\Math\BigDecimal;

/**
 * Pre-scoring configurable. Cada regla: "si <variable> <operador> <valor>" → suma su puntaje y,
 * si define decision_sugerida, la propone. Un dato no disponible (null) NO cumple la regla.
 *
 * Agregación (determinista):
 *   1. alguna regla cumplida sugiere 'rechazar'  → rechazar
 *   2. si no, alguna sugiere 'revisar'            → revisar
 *   3. si no cumple capacidad de pago             → rechazar
 *   4. si puntaje_total ≥ puntaje mínimo          → aprobar; si no → revisar
 *
 * El resultado es SIEMPRE una sugerencia: no cambia el estado de la solicitud ni habilita aprobar.
 */
final class MotorReglasEvaluacion
{
    /**
     * @param  iterable<ReglaEvaluacion>  $reglas
     * @param  array<string, BigDecimal|null>  $variables  clave = VariableEvaluacion::value
     */
    public function evaluar(iterable $reglas, array $variables, bool $cumpleCapacidad, int $puntajeMinimo): ResultadoReglas
    {
        $total = 0;
        $detalle = [];
        $sugerencias = [];

        foreach ($reglas as $regla) {
            $observado = $variables[$regla->variable->value] ?? null;
            $cumplida = $observado !== null && $regla->operador->evaluar($observado, $regla->valor);
            $puntaje = $cumplida ? $regla->puntaje : 0;
            $total += $puntaje;
            if ($cumplida && $regla->decision_sugerida !== null) {
                $sugerencias[] = $regla->decision_sugerida;
            }
            $detalle[] = ['regla' => $regla, 'observado' => $observado, 'cumplida' => $cumplida, 'puntaje' => $puntaje];
        }

        $decision = match (true) {
            in_array(DecisionSugerida::Rechazar, $sugerencias, true) => DecisionSugerida::Rechazar,
            in_array(DecisionSugerida::Revisar, $sugerencias, true) => DecisionSugerida::Revisar,
            ! $cumpleCapacidad => DecisionSugerida::Rechazar,
            $total >= $puntajeMinimo => DecisionSugerida::Aprobar,
            default => DecisionSugerida::Revisar,
        };

        return new ResultadoReglas($total, $decision, $detalle);
    }
}
