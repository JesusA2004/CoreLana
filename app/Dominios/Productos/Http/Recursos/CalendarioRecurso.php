<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\CalendarioOperativo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CalendarioOperativo
 */
final class CalendarioRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'clave' => $this->clave,
            'nombre' => $this->nombre,
            'sucursal_uuid' => $this->sucursal_id === null ? null : $this->whenLoaded('sucursal', fn () => $this->sucursal?->uuid),
            'dias_descanso' => $this->dias_descanso,
            'activo' => $this->activo,
        ];
    }
}
