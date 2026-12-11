<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\ComprobanteGasto;
use App\Dominios\Gastos\Servicios\ServicioCatalogosGasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ComprobanteGasto
 */
final class ComprobanteGastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ComprobanteGasto $c */
        $c = $this->resource;

        return [
            'uuid' => $c->uuid,
            'tipo' => $c->tipo->value,
            'nombre_original' => $c->nombre_original,
            'mime' => $c->mime,
            'tamano_bytes' => $c->tamano_bytes,
            'hash_sha256' => $c->hash_sha256,
            'cfdi' => $c->uuid_fiscal === null ? null : [
                'uuid_fiscal' => $c->uuid_fiscal,
                'version' => $c->version_cfdi,
                'rfc_emisor' => $c->rfc_emisor_cifrado !== null ? ServicioCatalogosGasto::enmascararRfc($c->rfc_emisor_cifrado) : null,
                'nombre_emisor' => $c->nombre_emisor,
                'subtotal' => $c->subtotal_cfdi !== null ? (string) $c->subtotal_cfdi : null,
                'iva' => $c->iva_cfdi !== null ? (string) $c->iva_cfdi : null,
                'total' => $c->total_cfdi !== null ? (string) $c->total_cfdi : null,
                'moneda' => $c->moneda_cfdi,
                'fecha_emision' => $c->fecha_emision?->toIso8601String(),
            ],
            'subido_en' => $c->created_at->toIso8601String(),
        ];
    }
}
