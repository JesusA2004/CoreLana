<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudSucursal extends FormRequest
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
        $actual = $this->route('sucursal');
        $req = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'codigo' => [$req, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/', ReglasOrganizacion::unico('sucursales', 'codigo', is_string($actual) ? $actual : null)],
            'nombre' => [$req, 'string', 'max:150'],
            'prefijo_contrato' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/', ReglasOrganizacion::unico('sucursales', 'prefijo_contrato', is_string($actual) ? $actual : null)],
            'region' => ['sometimes', 'nullable', 'uuid', ReglasOrganizacion::existe('regiones')],
            'zona' => ['sometimes', 'nullable', 'uuid', ReglasOrganizacion::existe('zonas')],
            'direccion' => ['sometimes', 'array'],
            'direccion.calle' => ['nullable', 'string', 'max:200'],
            'direccion.numero_exterior' => ['nullable', 'string', 'max:30'],
            'direccion.numero_interior' => ['nullable', 'string', 'max:30'],
            'direccion.colonia' => ['nullable', 'string', 'max:150'],
            'direccion.municipio' => ['nullable', 'string', 'max:150'],
            'direccion.estado' => ['nullable', 'string', 'max:100'],
            'direccion.codigo_postal' => ['nullable', 'string', 'max:10'],
            'direccion.pais' => ['nullable', 'string', 'size:2'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:30'],
            'zona_horaria' => ['sometimes', 'nullable', 'timezone:all'],
            'latitud' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'limite_efectivo' => ['sometimes', ...ReglasOrganizacion::decimal()],
            'limite_desembolso_diario' => ['sometimes', ...ReglasOrganizacion::decimal()],
            'responsable' => ['sometimes', 'nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function datos(): array
    {
        $v = $this->validated();
        $d = [];

        foreach (['codigo', 'nombre', 'prefijo_contrato', 'telefono', 'zona_horaria', 'latitud', 'longitud', 'limite_efectivo', 'limite_desembolso_diario'] as $c) {
            if (array_key_exists($c, $v)) {
                $d[$c] = $v[$c];
            }
        }

        if (isset($v['direccion']) && is_array($v['direccion'])) {
            foreach ($v['direccion'] as $c => $valor) {
                $d[$c === 'estado' ? 'estado_geografico' : $c] = $valor;
            }
        }

        return $d;
    }
}
