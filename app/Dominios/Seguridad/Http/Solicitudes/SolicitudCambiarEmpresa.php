<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;

final class SolicitudCambiarEmpresa extends FormRequest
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
        return ['empresa' => ['required', 'uuid']];
    }
}
