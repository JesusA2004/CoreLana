<?php

namespace App\Dominios\Originacion\Http\Recursos;

use App\Dominios\Originacion\Modelos\Prospecto;
use App\Dominios\Personas\Servicios\Enmascarador;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Teléfono, correo y CURP se exponen enmascarados.
 *
 * @mixin Prospecto
 */
final class ProspectoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'nombre_completo' => $this->nombre_completo,
            'telefono' => Enmascarador::telefono($this->telefono_cifrado),
            'correo' => Enmascarador::correo($this->correo_cifrado),
            'curp' => Enmascarador::curp($this->curp_cifrado),
            'origen' => $this->origen,
            'estado' => $this->estado->value,
            'asignado_a' => Presentador::uuidUsuario($this->asignado_usuario_id),
            'monto_interes' => Presentador::dec($this->monto_interes),
            'notas' => $this->notas,
            'persona' => $this->persona?->uuid,
            'cliente' => $this->cliente?->uuid,
            'convertido_en' => $this->convertido_en?->toIso8601String(),
            'motivo_descarte' => $this->motivo_descarte,
            'creado_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
