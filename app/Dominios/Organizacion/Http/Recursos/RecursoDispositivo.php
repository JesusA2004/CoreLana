<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nunca expone el hash del identificador.
 *
 * @mixin Dispositivo
 */
final class RecursoDispositivo extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'plataforma' => $this->plataforma->value,
            'nombre' => $this->nombre,
            'modelo' => $this->modelo,
            'version_app' => $this->version_app,
            'estado' => $this->estado->value,
            'usuario' => $this->whenLoaded('usuario', fn () => $this->usuario === null ? null : ['uuid' => $this->usuario->uuid, 'nombre' => $this->usuario->name]),
            'ultima_conexion_en' => $this->ultima_conexion_en?->toIso8601String(),
            'revocado_en' => $this->revocado_en?->toIso8601String(),
            'creado_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
