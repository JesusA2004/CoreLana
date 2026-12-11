<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Riesgos\Enums\VariableRiesgo;
use App\Dominios\Riesgos\Modelos\EvaluacionRiesgo;
use App\Dominios\Riesgos\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Evaluación de riesgo de una persona con la política vigente (resultado + motivos explicados).
 */
final class EvaluacionesRiesgoControlador extends ControladorRiesgos
{
    public function store(Request $request, EvaluacionRiesgoCredito $evaluador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::EVALUACION_EJECUTAR);
        $permitidas = array_values(array_filter(VariableRiesgo::valores(), fn (string $v) => ! VariableRiesgo::from($v)->esPropia()));
        $datos = $request->validate([
            'persona_uuid' => ['required', 'uuid'],
            'producto_uuid' => ['nullable', 'uuid'],
            'solicitud_credito_uuid' => ['nullable', 'uuid'],
            'variables' => ['sometimes', 'array:'.implode(',', $permitidas)],
            'variables.*' => ['nullable', 'string', 'regex:/^-?\d{1,18}(\.\d{1,12})?$/'],
        ]);

        $r = $evaluador->evaluar(
            $this->persona($datos['persona_uuid'])->id,
            $this->idProducto($datos['producto_uuid'] ?? null),
            $datos['variables'] ?? [],
            $this->idSolicitud($datos['solicitud_credito_uuid'] ?? null),
            $usuario->id,
        );

        return response()->json(['data' => Presentador::resultadoEvaluacion($r)], 201);
    }

    public function show(Request $request, string $evaluacion): JsonResponse
    {
        $this->autorizar($request, Permisos::EVALUACION_VER);

        return response()->json(['data' => Presentador::evaluacion($this->porUuid(EvaluacionRiesgo::class, $evaluacion, 'evaluacion', fn ($q) => $q->with('politica')))]);
    }
}
