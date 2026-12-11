<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudRegion extends FormRequest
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
        $actual = $this->route('region');
        $editar = $this->isMethod('PATCH');
        $req = $editar ? 'sometimes' : 'required';

        return [
            'clave' => [$req, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/', ReglasOrganizacion::unico('regiones', 'clave', is_string($actual) ? $actual : null)],
            'nombre' => [$req, 'string', 'max:150'],
            'responsable' => ['sometimes', 'nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()],
        ];
    }
}
