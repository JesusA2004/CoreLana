<?php

namespace App\Dominios\Productos\Http\Recursos;

use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\SeguroProducto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cargo o seguro.
 *
 * @mixin ConceptoConfigurable
 */
final class ConceptoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ConceptoConfigurable $c */
        $c = $this->resource;
        $datos = [
            'uuid' => $c->uuid,
            'clave' => $c->clave,
            'nombre' => $c->nombre,
            'momento' => $c->momento->value,
            'forma_cobro' => $c->forma_cobro->value,
            'tipo_calculo' => $c->tipo_calculo->value,
            'monto' => $c->monto === null ? null : (string) $c->monto->toScale(2),
            'tasa' => $c->tasa === null ? null : (string) $c->tasa->toScale(12),
            'periodicidad' => $c->periodicidad?->value,
            'aplica_iva' => $c->aplica_iva,
            'cuenta_contable_concepto' => $c->cuenta_contable_concepto,
        ];
        if ($c instanceof CargoProducto) {
            $datos['tipo_concepto'] = $c->tipo_concepto->value;
        }
        if ($c instanceof SeguroProducto) {
            $datos['aseguradora'] = $c->aseguradora;
            $datos['obligatorio'] = $c->obligatorio;
        }

        return $datos;
    }
}
