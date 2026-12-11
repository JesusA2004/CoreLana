<?php

namespace App\Dominios\Contabilidad\Http\Recursos;

use App\Dominios\Contabilidad\Modelos\CuentaContable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CuentaContable
 */
final class CuentaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CuentaContable $cuenta */
        $cuenta = $this->resource;

        return [
            'uuid' => $cuenta->uuid,
            'codigo' => $cuenta->codigo,
            'nombre' => $cuenta->nombre,
            'nivel' => $cuenta->nivel,
            'codigo_padre' => $cuenta->relationLoaded('padre') ? $cuenta->padre?->codigo : null,
            'naturaleza' => $cuenta->naturaleza->value,
            'tipo' => $cuenta->tipo->value,
            'acepta_movimientos' => $cuenta->acepta_movimientos,
            'requiere_auxiliar' => $cuenta->requiere_auxiliar,
            'moneda' => $cuenta->moneda,
            'codigo_agrupador' => $cuenta->codigo_agrupador,
            'activa' => $cuenta->activa,
        ];
    }
}
