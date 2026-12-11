<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\ConciliacionBancaria;
use App\Dominios\Tesoreria\Modelos\PartidaConciliacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ConciliacionBancaria */
final class ConciliacionRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'estado' => $this->estado->value,
            'metodo' => $this->metodo->value,
            'total_movimientos' => (string) $this->total_movimientos,
            'total_operaciones' => (string) $this->total_operaciones,
            'automatica' => $this->conciliado_por === null && $this->movimiento_bancario_id === null,
            'movimiento_uuid' => $this->relationLoaded('movimientoBancario') ? $this->movimientoBancario?->uuid : null,
            'motivo_excepcion' => $this->motivo_excepcion,
            'candidatos' => $this->candidatos,
            'motivo' => $this->motivo,
            'deshecha_en' => $this->deshecha_en?->toIso8601String(),
            'partidas' => $this->relationLoaded('partidas') ? $this->partidas->map(fn (PartidaConciliacion $p) => [
                'lado' => $p->lado,
                'movimiento_uuid' => $p->relationLoaded('movimientoBancario') ? $p->movimientoBancario?->uuid : null,
                'operacion_tipo' => $p->operacion_tipo,
                'operacion_uuid' => $p->operacion_uuid,
                'monto' => (string) $p->monto,
                'activa' => $p->activa,
            ])->values()->all() : null,
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
