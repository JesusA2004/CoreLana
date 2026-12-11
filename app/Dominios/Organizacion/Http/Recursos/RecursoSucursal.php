<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Sucursal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Sucursal
 */
final class RecursoSucursal extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'codigo' => $this->codigo,
            'prefijo_contrato' => $this->prefijo_contrato,
            'nombre' => $this->nombre,
            'estado' => $this->estado->value,
            'region_uuid' => $this->whenLoaded('region', fn () => $this->region?->uuid),
            'zona_uuid' => $this->whenLoaded('zona', fn () => $this->zona?->uuid),
            'responsable_uuid' => $this->whenLoaded('responsable', fn () => $this->responsable?->uuid),
            'direccion' => [
                'calle' => $this->calle,
                'numero_exterior' => $this->numero_exterior,
                'numero_interior' => $this->numero_interior,
                'colonia' => $this->colonia,
                'municipio' => $this->municipio,
                'estado' => $this->estado_geografico,
                'codigo_postal' => $this->codigo_postal,
                'pais' => $this->pais,
            ],
            'telefono' => $this->telefono,
            'zona_horaria' => $this->zona_horaria,
            'ubicacion' => $this->latitud === null ? null : ['latitud' => $this->latitud, 'longitud' => $this->longitud],
            'limite_efectivo' => $this->limite_efectivo === null ? null : (string) $this->limite_efectivo,
            'limite_desembolso_diario' => $this->limite_desembolso_diario === null ? null : (string) $this->limite_desembolso_diario,
            'distancia_metros' => $this->when(array_key_exists('distancia_metros', $this->resource->getAttributes()), fn () => round((float) $this->resource->getAttribute('distancia_metros'), 2)),
            'creado_en' => $this->created_at?->toIso8601String(),
            'actualizado_en' => $this->updated_at?->toIso8601String(),
        ];
    }
}
