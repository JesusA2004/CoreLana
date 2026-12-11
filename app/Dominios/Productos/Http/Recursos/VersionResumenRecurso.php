<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\VersionProducto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Datos de flujo de una versión (sin la configuración completa).
 *
 * @mixin VersionProducto
 */
final class VersionResumenRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'numero_version' => $this->numero_version,
            'estado' => $this->estado->value,
            'vigente_desde' => $this->vigente_desde?->toIso8601String(),
            'vigente_hasta' => $this->vigente_hasta?->toIso8601String(),
            'publicacion_solicitada' => $this->publicacion_solicitada_en !== null,
            'publicacion_solicitada_en' => $this->publicacion_solicitada_en?->toIso8601String(),
            'publicada_en' => $this->publicada_en?->toIso8601String(),
            'retirada_en' => $this->retirada_en?->toIso8601String(),
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
