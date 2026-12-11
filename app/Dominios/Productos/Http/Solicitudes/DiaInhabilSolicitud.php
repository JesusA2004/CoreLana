<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\Productos\Permisos;

final class DiaInhabilSolicitud extends SolicitudProductos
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
        return [
            'fecha' => ['required', 'date_format:Y-m-d'],
            'descripcion' => ['required', 'string', 'max:200'],
        ];
    }
}
