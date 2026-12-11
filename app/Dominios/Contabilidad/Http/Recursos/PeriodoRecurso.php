<?php

namespace App\Dominios\Contabilidad\Http\Recursos;

use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PeriodoContable
 */
final class PeriodoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PeriodoContable $periodo */
        $periodo = $this->resource;

        return [
            'uuid' => $periodo->uuid,
            'anio' => $periodo->anio,
            'mes' => $periodo->mes,
            'fecha_inicio' => $periodo->fecha_inicio->toDateString(),
            'fecha_fin' => $periodo->fecha_fin->toDateString(),
            'estado' => $periodo->estado->value,
            'bloqueado_en' => $periodo->bloqueado_en?->toIso8601String(),
        ];
    }
}
