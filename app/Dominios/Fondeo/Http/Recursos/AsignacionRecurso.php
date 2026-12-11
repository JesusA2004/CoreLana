<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Recursos;

use App\Dominios\Fondeo\Modelos\AsignacionCarteraFondeo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `credito_id` no se expone (id interno): cuando exista Créditos se publicará `credito_uuid`.
 *
 * @mixin AsignacionCarteraFondeo
 */
final class AsignacionRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AsignacionCarteraFondeo $a */
        $a = $this->resource;

        return [
            'uuid' => $a->uuid,
            'fuente_uuid' => $a->fuente->uuid,
            'tipo' => $a->tipo->value,
            'monto_asignado' => (string) $a->monto_asignado,
            'fecha_asignacion' => $a->fecha_asignacion->toDateString(),
            'fecha_liberacion' => $a->fecha_liberacion?->toDateString(),
            'motivo_liberacion' => $a->motivo_liberacion,
            'estado' => $a->estado->value,
        ];
    }
}
