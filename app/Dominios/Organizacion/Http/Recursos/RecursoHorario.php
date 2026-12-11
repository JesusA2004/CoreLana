<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin HorarioOperacion
 */
final class RecursoHorario extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'sucursal_uuid' => $this->whenLoaded('sucursal', fn () => $this->sucursal?->uuid),
            'nodo_uuid' => $this->whenLoaded('nodoOperativo', fn () => $this->nodoOperativo?->uuid),
            'dia_semana' => $this->dia_semana,
            'apertura' => substr($this->apertura, 0, 5),
            'cierre' => substr($this->cierre, 0, 5),
            'zona_horaria' => $this->zona_horaria,
            'activo' => $this->activo,
        ];
    }
}
