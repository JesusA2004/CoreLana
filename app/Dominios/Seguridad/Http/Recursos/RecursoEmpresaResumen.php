<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Empresa;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Empresa
 */
final class RecursoEmpresaResumen extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'clave' => $this->clave,
            'nombre' => $this->nombre_comercial,
            'moneda_base' => $this->moneda_base,
            'zona_horaria' => $this->zona_horaria,
        ];
    }
}
