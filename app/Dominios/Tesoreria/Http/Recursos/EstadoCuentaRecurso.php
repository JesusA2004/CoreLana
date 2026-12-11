<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin EstadoCuentaBancario */
final class EstadoCuentaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'cuenta_bancaria_uuid' => $this->relationLoaded('cuentaBancaria') ? $this->cuentaBancaria->uuid : null,
            'archivo_nombre' => $this->archivo_nombre,
            'archivo_hash' => $this->archivo_hash,
            'estado' => $this->estado,
            'periodo_desde' => $this->periodo_desde?->toDateString(),
            'periodo_hasta' => $this->periodo_hasta?->toDateString(),
            'saldo_inicial' => $this->saldo_inicial !== null ? (string) $this->saldo_inicial : null,
            'saldo_final' => $this->saldo_final !== null ? (string) $this->saldo_final : null,
            'total_cargos' => (string) $this->total_cargos,
            'total_abonos' => (string) $this->total_abonos,
            'lineas_leidas' => $this->lineas_leidas,
            'lineas_importadas' => $this->lineas_importadas,
            'lineas_duplicadas' => $this->lineas_duplicadas,
            'lineas_invalidas' => $this->lineas_invalidas,
            'reporte' => $this->reporte,
            'importado_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
