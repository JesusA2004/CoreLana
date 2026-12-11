<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\Productos\Enums\TipoProducto;
use App\Dominios\Productos\Permisos;
use Illuminate\Validation\Rule;

final class ProductoSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return $this->esCreacion() ? Permisos::PRODUCTO_CREAR : Permisos::PRODUCTO_EDITAR;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $r = $this->requerido();

        return [
            'clave' => [$r, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'nombre' => [$r, 'string', 'max:200'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tipo' => [$r, Rule::enum(TipoProducto::class)],
            'con_garantia' => ['sometimes', 'boolean:strict'],
            'requiere_autorizacion_dual' => ['sometimes', 'boolean:strict'],
        ];
    }
}
