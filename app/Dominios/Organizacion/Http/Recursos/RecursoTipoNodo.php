<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Recursos;

use App\Dominios\Organizacion\Modelos\TipoNodo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TipoNodo
 */
final class RecursoTipoNodo extends JsonResource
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
            'tipo_base' => $this->tipo_base->value,
            'es_movil' => $this->es_movil,
            'requiere_geocerca' => $this->requiere_geocerca,
            'activo' => $this->activo,
        ];
    }
}
