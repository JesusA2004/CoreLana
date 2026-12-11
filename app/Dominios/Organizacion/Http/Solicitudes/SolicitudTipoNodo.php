<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use App\Dominios\Organizacion\Enums\TipoBaseNodo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SolicitudTipoNodo extends FormRequest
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
        $actual = $this->route('tipoNodo');
        $req = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'clave' => [$req, 'string', 'max:40', 'regex:/^[a-z0-9_]+$/', ReglasOrganizacion::unico('tipos_nodo', 'clave', is_string($actual) ? $actual : null)],
            'nombre' => [$req, 'string', 'max:120'],
            'tipo_base' => [$req, Rule::enum(TipoBaseNodo::class)],
            'es_movil' => ['sometimes', 'boolean'],
            'requiere_geocerca' => ['sometimes', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ];
    }
}
