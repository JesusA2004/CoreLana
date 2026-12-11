<?php

namespace App\Dominios\Originacion\Http\Recursos;

use App\Dominios\Originacion\Modelos\Comite;
use App\Dominios\Originacion\Modelos\MiembroComite;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Comite
 */
final class ComiteRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'nombre' => $this->nombre,
            'quorum' => $this->quorum,
            'activo' => $this->activo,
            'miembros' => MiembroComite::query()->where('comite_id', $this->id)->orderBy('id')->get()->map(fn (MiembroComite $m) => [
                'uuid' => $m->uuid, 'usuario' => Presentador::uuidUsuario($m->usuario_id), 'rol' => $m->rol, 'activo' => $m->activo,
            ])->values()->all(),
        ];
    }
}
