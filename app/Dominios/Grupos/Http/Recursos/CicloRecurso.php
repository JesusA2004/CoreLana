<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Http\Recursos;

use App\Dominios\Grupos\Modelos\CicloGrupo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso paginable (cursor) que delega en PresentadorGrupos::ciclo().
 *
 * @property-read CicloGrupo $resource
 */
final class CicloRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return PresentadorGrupos::ciclo($this->resource);
    }
}
