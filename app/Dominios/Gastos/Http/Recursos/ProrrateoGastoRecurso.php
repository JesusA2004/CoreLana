<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Enums\TipoDestinoProrrateo;
use App\Dominios\Gastos\Modelos\ProrrateoGasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProrrateoGasto
 */
final class ProrrateoGastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ProrrateoGasto $p */
        $p = $this->resource;
        $destino = match ($p->destino_tipo) {
            TipoDestinoProrrateo::Usuario => $p->relationLoaded('usuario') && $p->usuario !== null ? ['uuid' => $p->usuario->uuid, 'nombre' => $p->usuario->name] : null,
            TipoDestinoProrrateo::Ruta => $p->relationLoaded('ruta') && $p->ruta !== null ? ['uuid' => $p->ruta->uuid, 'nombre' => $p->ruta->nombre] : null,
            TipoDestinoProrrateo::Sucursal => $p->relationLoaded('sucursal') && $p->sucursal !== null ? ['uuid' => $p->sucursal->uuid, 'nombre' => $p->sucursal->nombre] : null,
        };

        return [
            'destino_tipo' => $p->destino_tipo->value,
            'destino' => $destino,
            'porcentaje' => (string) $p->porcentaje,
            'monto' => (string) $p->monto,
        ];
    }
}
