<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Contratos;

use App\Dominios\Riesgos\Datos\ResultadoEvaluacionRiesgo;
use App\Dominios\Riesgos\Servicios\EvaluadorRiesgo;
use Brick\Math\BigDecimal;
use Illuminate\Container\Attributes\Bind;

/**
 * Puerto público de Riesgos para Originación (evaluación crediticia) y otros dominios.
 *
 * Uso desde Originación (EvaluarSolicitud), dentro de su transacción:
 *   $r = app(EvaluacionRiesgoCredito::class)->evaluar($personaId, $productoId, [
 *       'ratio_cuota_ingreso' => $cap->ratioCuotaIngreso, 'edad' => BigDecimal::of($edad), ...
 *   ], $solicitudId, $usuarioId);
 *   'consulta_buro_id' => $r->consultaBuroId, decisión sugerida = DecisionSugerida::from($r->resultado->value)
 *   motivos: $r->motivos (clave, variable, umbral, observado, explicación).
 *
 * Las variables de buró y listas de control las obtiene Riesgos (no se aceptan del llamador).
 * Sin política publicada lanza ErrorRiesgos (riesgos.sin_politica_publicada): falla cerrado.
 */
#[Bind(EvaluadorRiesgo::class)]
interface EvaluacionRiesgoCredito
{
    /**
     * @param  array<string, BigDecimal|int|string|bool|null>  $variablesSolicitud  Llaves de VariableRiesgo
     */
    public function evaluar(int $personaId, ?int $productoCrediticioId, array $variablesSolicitud = [], ?int $solicitudCreditoId = null, ?int $usuarioId = null): ResultadoEvaluacionRiesgo;

    /** Id de la última consulta de buró válida (exitosa o sin hit) de la persona, o null. */
    public function ultimaConsultaValida(int $personaId): ?int;
}
