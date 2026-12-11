<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use App\Dominios\Organizacion\Enums\TipoGeocerca;
use App\Dominios\Organizacion\Enums\VinculoGeocerca;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SolicitudGeocerca extends FormRequest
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
        $req = $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'nombre' => [$req, 'string', 'max:150'],
            'tipo' => [$req, Rule::enum(TipoGeocerca::class)],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_if:tipo,circulo'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_if:tipo,circulo'],
            'radio_metros' => ['nullable', 'numeric', 'gt:0', 'max:100000', 'required_if:tipo,circulo'],
            'geometria' => ['nullable', 'array', 'required_if:tipo,poligono'],
            'geometria.type' => ['required_with:geometria', 'in:Polygon,MultiPolygon'],
            'geometria.coordinates' => ['required_with:geometria', 'array', 'min:1'],
            'activa' => ['sometimes', 'boolean'],
            'vinculo' => ['sometimes', 'nullable', 'array'],
            'vinculo.tipo' => ['required_with:vinculo', Rule::enum(VinculoGeocerca::class)],
            'vinculo.uuid' => ['required_with:vinculo', 'uuid'],
        ];
    }
}
