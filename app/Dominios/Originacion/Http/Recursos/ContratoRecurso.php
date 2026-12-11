<?php

namespace App\Dominios\Originacion\Http\Recursos;

use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\FirmaContrato;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Contrato
 */
final class ContratoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'numero_contrato' => $this->numero_contrato,
            'estado' => $this->estado->value,
            'version_plantilla' => $this->version_plantilla,
            'plantilla_ejemplo' => $this->plantilla_ejemplo,
            'numero_reca' => $this->numero_reca,
            'hash_sha256' => $this->hash_sha256,
            'generado_en' => $this->generado_en->toIso8601String(),
            'firmado_en' => $this->firmado_en?->toIso8601String(),
            'cancelado_en' => $this->cancelado_en?->toIso8601String(),
            'firmas' => FirmaContrato::query()->where('contrato_id', $this->id)->orderBy('id')->get()->map(fn (FirmaContrato $f) => [
                'uuid' => $f->uuid,
                'rol' => $f->rol->value,
                'metodo' => $f->metodo,
                'firmado_en' => $f->firmado_en->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
