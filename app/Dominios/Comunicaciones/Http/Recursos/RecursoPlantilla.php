<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PlantillaMensaje
 */
final class RecursoPlantilla extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'clave' => $this->clave,
            'canal' => $this->canal->value,
            'idioma' => $this->idioma,
            'version' => $this->version,
            'categoria' => $this->categoria->value,
            'asunto' => $this->asunto,
            'cuerpo' => $this->cuerpo,
            'activa' => $this->activa,
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
