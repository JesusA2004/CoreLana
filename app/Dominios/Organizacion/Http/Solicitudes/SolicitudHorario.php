<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudHorario extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $crear = ! $this->isMethod('PATCH');
        $req = $crear ? 'required' : 'sometimes';

        return [
            'sucursal' => $crear ? ['nullable', 'uuid', 'required_without:nodo', 'prohibits:nodo', ReglasOrganizacion::existe('sucursales')] : ['prohibited'],
            'nodo' => $crear ? ['nullable', 'uuid', 'required_without:sucursal', ReglasOrganizacion::existe('nodos_operativos')] : ['prohibited'],
            'dia_semana' => [$req, 'integer', 'between:1,7'],
            'apertura' => [$req, 'date_format:H:i'],
            'cierre' => [$req, 'date_format:H:i', 'after:apertura'],
            'zona_horaria' => ['sometimes', 'nullable', 'timezone:all'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }
}
