<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\Productos\Permisos;

final class CalendarioSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return Permisos::CALENDARIO_GESTIONAR;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $r = $this->requerido();

        return [
            'clave' => [$r, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'nombre' => [$r, 'string', 'max:150'],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
            'dias_descanso' => ['sometimes', 'array', 'list', 'max:6'],
            'dias_descanso.*' => ['integer:strict', 'distinct', 'between:1,7'],
            'activo' => ['sometimes', 'boolean:strict'],
        ];
    }
}
