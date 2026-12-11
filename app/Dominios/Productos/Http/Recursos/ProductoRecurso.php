<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProductoCrediticio
 */
final class ProductoRecurso extends JsonResource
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
            'descripcion' => $this->descripcion,
            'tipo' => $this->tipo->value,
            'con_garantia' => $this->con_garantia,
            'requiere_autorizacion_dual' => $this->requiere_autorizacion_dual,
            'estado' => $this->estado->value,
            'version_vigente' => $this->whenLoaded('versionVigente', fn () => $this->versionVigente === null ? null : [
                'uuid' => $this->versionVigente->uuid,
                'numero_version' => $this->versionVigente->numero_version,
                'vigente_desde' => $this->versionVigente->vigente_desde?->toIso8601String(),
            ]),
            'creado_en' => $this->created_at?->toIso8601String(),
            'actualizado_en' => $this->updated_at?->toIso8601String(),
        ];
    }
}
