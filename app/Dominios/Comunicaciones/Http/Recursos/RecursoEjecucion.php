<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\EjecucionRecordatorio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin EjecucionRecordatorio
 */
final class RecursoEjecucion extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'programada_para' => $this->programada_para->toIso8601String(),
            'es_prueba' => $this->es_prueba,
            'estado' => $this->estado->value,
            'iniciada_en' => $this->iniciada_en->toIso8601String(),
            'finalizada_en' => $this->finalizada_en?->toIso8601String(),
            'candidatos' => $this->candidatos,
            'encoladas' => $this->encoladas,
            'duplicadas' => $this->duplicadas,
            'omitidas_filtro' => $this->omitidas_filtro,
            'omitidas_limite' => $this->omitidas_limite,
            'omitidas_consentimiento' => $this->omitidas_consentimiento,
            'errores' => $this->errores,
            'detalle' => $this->detalle,
        ];
    }
}
