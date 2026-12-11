<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\Notificacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Notificacion
 */
final class RecursoNotificacion extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'categoria' => $this->categoria->value,
            'prioridad' => $this->prioridad->value,
            'titulo' => $this->titulo,
            'cuerpo' => $this->cuerpo,
            'datos' => $this->datos ?? (object) [],
            'leida' => $this->leida_en !== null,
            'leida_en' => $this->leida_en?->toIso8601String(),
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
