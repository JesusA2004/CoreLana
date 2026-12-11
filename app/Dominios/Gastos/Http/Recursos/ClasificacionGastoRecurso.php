<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\ClasificacionGasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClasificacionGasto
 */
final class ClasificacionGastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ClasificacionGasto $c */
        $c = $this->resource;

        return [
            'uuid' => $c->uuid,
            'clave' => $c->clave,
            'nombre' => $c->nombre,
            'tipo_kpi' => $c->tipo_kpi->value,
            'cuenta_para_opex' => $c->cuenta_para_opex,
            'cuenta_para_ebitda' => $c->cuenta_para_ebitda,
            'activa' => $c->activa,
            'orden' => $c->orden,
        ];
    }
}
