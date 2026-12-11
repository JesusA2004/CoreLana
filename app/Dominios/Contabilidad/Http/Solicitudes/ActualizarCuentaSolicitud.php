<?php

namespace App\Dominios\Contabilidad\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Solo atributos no estructurales (la estructura es inmutable con movimientos).
 */
final class ActualizarCuentaSolicitud extends FormRequest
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
            'nombre' => ['sometimes', 'string', 'max:200'],
            'activa' => ['sometimes', 'boolean'],
            'requiere_auxiliar' => ['sometimes', 'boolean'],
            'codigo_agrupador' => ['sometimes', 'nullable', 'string', 'max:20'],
        ];
    }
}
