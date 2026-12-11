<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LayoutEstadoCuenta */
final class LayoutRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'nombre' => $this->nombre,
            'banco_uuid' => $this->relationLoaded('banco') ? $this->banco?->uuid : null,
            'formato' => $this->formato->value,
            'delimitador' => $this->delimitador,
            'codificacion' => $this->codificacion,
            'filas_encabezado' => $this->filas_encabezado,
            'formato_fecha' => $this->formato_fecha,
            'separador_decimal' => $this->separador_decimal,
            'separador_miles' => $this->separador_miles,
            'mapeo' => $this->mapeo,
            'activo' => $this->activo,
        ];
    }
}
