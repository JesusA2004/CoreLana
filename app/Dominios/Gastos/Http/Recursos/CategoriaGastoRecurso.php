<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\CategoriaGasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CategoriaGasto
 */
final class CategoriaGastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CategoriaGasto $c */
        $c = $this->resource;

        return [
            'uuid' => $c->uuid,
            'clave' => $c->clave,
            'nombre' => $c->nombre,
            'padre' => $c->relationLoaded('padre') && $c->padre !== null ? $c->padre->uuid : null,
            'clasificacion' => $c->relationLoaded('clasificacion') && $c->clasificacion !== null ? ['uuid' => $c->clasificacion->uuid, 'clave' => $c->clasificacion->clave, 'tipo_kpi' => $c->clasificacion->tipo_kpi->value] : null,
            'cuenta_contable' => $c->relationLoaded('cuentaContable') && $c->cuentaContable !== null ? $c->cuentaContable->codigo : null,
            'requiere_comprobante' => $c->requiere_comprobante,
            'requiere_autorizacion_desde' => $c->requiere_autorizacion_desde !== null ? (string) $c->requiere_autorizacion_desde : null,
            'autorizacion_dual_desde' => $c->autorizacion_dual_desde !== null ? (string) $c->autorizacion_dual_desde : null,
            'iva_aplicable' => $c->iva_aplicable,
            'tasa_iva' => (string) $c->tasa_iva,
            'nombre_lendus' => $c->nombre_lendus,
            'alcance_por_omision' => $c->alcance_por_omision?->value,
            'activa' => $c->activa,
            'orden' => $c->orden,
        ];
    }
}
