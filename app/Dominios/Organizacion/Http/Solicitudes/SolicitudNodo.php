<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudNodo extends FormRequest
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
        $actual = $this->route('nodo');
        $crear = ! $this->isMethod('PATCH');
        $req = $crear ? 'required' : 'sometimes';

        return [
            'codigo' => [$req, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/', ReglasOrganizacion::unico('nodos_operativos', 'codigo', is_string($actual) ? $actual : null)],
            'nombre' => [$req, 'string', 'max:150'],
            'sucursal' => $crear ? ['required', 'uuid', ReglasOrganizacion::existe('sucursales')] : ['prohibited'],
            'tipo_nodo' => [$req, 'uuid', ReglasOrganizacion::existe('tipos_nodo')],
            'responsable' => $crear ? ['nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()] : ['prohibited'],
            'limite_efectivo' => ['sometimes', ...ReglasOrganizacion::decimal()],
            'latitud' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'cobertura' => ['sometimes', 'nullable', 'array'],
            'cobertura.type' => ['required_with:cobertura', 'in:Polygon,MultiPolygon'],
            'cobertura.coordinates' => ['required_with:cobertura', 'array'],
        ];
    }
}
