<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudZona extends FormRequest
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
        $actual = $this->route('zona');
        $editar = $this->isMethod('PATCH');
        $req = $editar ? 'sometimes' : 'required';

        return [
            'clave' => [$req, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/', ReglasOrganizacion::unico('zonas', 'clave', is_string($actual) ? $actual : null)],
            'nombre' => [$req, 'string', 'max:150'],
            'region' => $editar ? ['prohibited'] : ['nullable', 'uuid', ReglasOrganizacion::existe('regiones')],
            'responsable' => ['sometimes', 'nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()],
        ];
    }
}
