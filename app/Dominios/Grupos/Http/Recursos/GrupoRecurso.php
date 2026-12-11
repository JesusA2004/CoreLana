<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Http\Recursos;

use App\Dominios\Grupos\Modelos\GrupoSolidario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso paginable (cursor) que delega en PresentadorGrupos::grupo().
 *
 * @property-read GrupoSolidario $resource
 */
final class GrupoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return PresentadorGrupos::grupo($this->resource);
    }
}
