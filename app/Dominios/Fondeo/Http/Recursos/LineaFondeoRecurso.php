<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Recursos;

use App\Dominios\Fondeo\Modelos\LineaFondeo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LineaFondeo
 */
final class LineaFondeoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var LineaFondeo $l */
        $l = $this->resource;

        return [
            'uuid' => $l->uuid,
            'folio' => $l->folio,
            'fuente_uuid' => $l->fuente->uuid,
            'contrato' => $l->contrato,
            'moneda' => $l->moneda,
            'revolvente' => $l->revolvente,
            'monto_autorizado' => (string) $l->monto_autorizado,
            'monto_dispuesto' => (string) $l->monto_dispuesto,
            'monto_amortizado' => (string) $l->monto_amortizado,
            'monto_disponible' => (string) $l->monto_disponible,
            'tasa_anual' => $l->tasa_anual !== null ? (string) $l->tasa_anual : null,
            'vigente_desde' => $l->vigente_desde->toDateString(),
            'vigente_hasta' => $l->vigente_hasta->toDateString(),
            'estado' => $l->estado->value,
        ];
    }
}
