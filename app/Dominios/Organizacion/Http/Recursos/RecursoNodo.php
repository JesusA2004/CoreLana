<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\NodoOperativo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NodoOperativo
 */
final class RecursoNodo extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'codigo' => $this->codigo,
            'nombre' => $this->nombre,
            'estado_operativo' => $this->estado_operativo->value,
            'sucursal_uuid' => $this->whenLoaded('sucursal', fn () => $this->sucursal->uuid),
            'tipo_nodo' => $this->whenLoaded('tipoNodo', fn () => new RecursoTipoNodo($this->tipoNodo)),
            'responsable_uuid' => $this->whenLoaded('responsable', fn () => $this->responsable?->uuid),
            'limite_efectivo' => $this->limite_efectivo === null ? null : (string) $this->limite_efectivo,
            'ubicacion' => $this->latitud === null ? null : ['latitud' => $this->latitud, 'longitud' => $this->longitud],
            'creado_en' => $this->created_at?->toIso8601String(),
            'actualizado_en' => $this->updated_at?->toIso8601String(),
        ];
    }
}
