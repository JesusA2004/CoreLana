<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProgramacionRecordatorio
 */
final class RecursoProgramacion extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'nombre' => $this->nombre,
            'activa' => $this->activa,
            'plantilla_clave' => $this->plantilla_clave,
            'canales' => $this->canales,
            'audiencia' => $this->audiencia,
            'periodicidad' => $this->periodicidad->value,
            'hora' => substr($this->hora, 0, 5),
            'dia_semana' => $this->dia_semana,
            'dia_mes' => $this->dia_mes,
            'ventana_inicio' => substr($this->ventana_inicio, 0, 5),
            'ventana_fin' => substr($this->ventana_fin, 0, 5),
            'limite_por_cliente_dia' => $this->limite_por_cliente_dia,
            'vigente_desde' => $this->vigente_desde->toDateString(),
            'vigente_hasta' => $this->vigente_hasta?->toDateString(),
            'pausada_en' => $this->pausada_en?->toIso8601String(),
            'ultima_ejecucion_en' => $this->ultima_ejecucion_en?->toIso8601String(),
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
