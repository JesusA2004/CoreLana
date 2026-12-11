<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\ReglaTasa;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ReglaTasa
 */
final class ReglaTasaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'nombre' => $this->nombre,
            'prioridad' => $this->prioridad,
            'monto_minimo' => $this->monto_minimo === null ? null : (string) $this->monto_minimo->toScale(2),
            'monto_maximo' => $this->monto_maximo === null ? null : (string) $this->monto_maximo->toScale(2),
            'plazo_minimo' => $this->plazo_minimo,
            'plazo_maximo' => $this->plazo_maximo,
            'frecuencias' => $this->frecuencias,
            'ciclo_minimo' => $this->ciclo_minimo,
            'ciclo_maximo' => $this->ciclo_maximo,
            'segmentos' => $this->segmentos,
            'sucursales' => $this->sucursales,
            'vigente_desde' => $this->vigente_desde?->format('Y-m-d'),
            'vigente_hasta' => $this->vigente_hasta?->format('Y-m-d'),
            'tasa_anual' => (string) $this->tasa_anual->toScale(12),
            'tasa_moratoria_anual' => $this->tasa_moratoria_anual === null ? null : (string) $this->tasa_moratoria_anual->toScale(12),
        ];
    }
}
