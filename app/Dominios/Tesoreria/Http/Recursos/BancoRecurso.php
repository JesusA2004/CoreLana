<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\Banco;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Banco */
final class BancoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'clave_banxico' => $this->clave_banxico,
            'codigo_spei' => $this->codigo_spei,
            'nombre' => $this->nombre,
            'nombre_corto' => $this->nombre_corto,
            'activo' => $this->activo,
        ];
    }
}
