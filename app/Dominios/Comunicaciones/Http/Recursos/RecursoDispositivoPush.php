<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nunca expone el token.
 *
 * @mixin DispositivoPush
 */
final class RecursoDispositivoPush extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'plataforma' => $this->plataforma->value,
            'app' => $this->app->value,
            'identificador_dispositivo' => $this->identificador_dispositivo,
            'version_app' => $this->version_app,
            'activo' => $this->activo,
            'ultima_actualizacion' => $this->ultima_actualizacion->toIso8601String(),
        ];
    }
}
