<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Http\Recursos;

use App\Dominios\Grupos\Modelos\IntegranteGrupo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso paginable (cursor) que delega en PresentadorGrupos::integrante().
 *
 * @property-read IntegranteGrupo $resource
 */
final class IntegranteRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return PresentadorGrupos::integrante($this->resource);
    }
}
