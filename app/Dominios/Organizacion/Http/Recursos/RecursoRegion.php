<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Region;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Region
 */
final class RecursoRegion extends JsonResource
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
            'estado' => $this->estado->value,
            'responsable_uuid' => $this->whenLoaded('responsable', fn () => $this->responsable?->uuid),
            'creado_en' => $this->created_at?->toIso8601String(),
            'actualizado_en' => $this->updated_at?->toIso8601String(),
        ];
    }
}
