<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Recursos;

use App\Dominios\Fondeo\Modelos\PagoPasivo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PagoPasivo
 */
final class PagoPasivoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PagoPasivo $p */
        $p = $this->resource;

        return [
            'uuid' => $p->uuid,
            'folio' => $p->folio,
            'disposicion_uuid' => $p->disposicion->uuid,
            'fecha_pago' => $p->fecha_pago->toDateString(),
            'monto_total' => (string) $p->monto_total,
            'capital' => (string) $p->capital,
            'interes' => (string) $p->interes,
            'interes_devengado_aplicado' => (string) $p->interes_devengado_aplicado,
            'comision' => (string) $p->comision,
            'referencia' => $p->referencia,
            'registrado_en' => $p->registrado_en->toIso8601String(),
        ];
    }
}
