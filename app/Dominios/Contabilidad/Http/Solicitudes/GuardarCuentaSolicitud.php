<?php

namespace App\Dominios\Contabilidad\Http\Solicitudes;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class GuardarCuentaSolicitud extends FormRequest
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
        return [
            'codigo' => ['required', 'string', 'max:40', 'regex:/^[0-9A-Za-z]+(\.[0-9A-Za-z]+)*$/'],
            'nombre' => ['required', 'string', 'max:200'],
            'padre' => ['nullable', 'string', 'max:40'],
            'tipo' => ['nullable', Rule::enum(TipoCuenta::class)],
            'naturaleza' => ['nullable', Rule::enum(NaturalezaCuenta::class)],
            'acepta_movimientos' => ['sometimes', 'boolean'],
            'requiere_auxiliar' => ['sometimes', 'boolean'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'codigo_agrupador' => ['nullable', 'string', 'max:20'],
        ];
    }
}
