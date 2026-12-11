<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\ProveedorGasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * RFC enmascarado; completo solo si el controlador marcó `gastos.ver_rfc` (permiso + auditoría).
 *
 * @mixin ProveedorGasto
 */
final class ProveedorGastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ProveedorGasto $p */
        $p = $this->resource;
        $completo = (bool) $request->attributes->get('gastos.ver_rfc', false);

        return [
            'uuid' => $p->uuid,
            'nombre' => $p->nombre,
            'rfc' => $completo ? $p->rfc_cifrado : $p->rfc_mascara,
            'activo' => $p->activo,
        ];
    }
}
