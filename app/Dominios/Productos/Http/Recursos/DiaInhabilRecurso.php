<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\DiaInhabil;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DiaInhabil
 */
final class DiaInhabilRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'fecha' => $this->fecha->format('Y-m-d'),
            'descripcion' => $this->descripcion,
        ];
    }
}
