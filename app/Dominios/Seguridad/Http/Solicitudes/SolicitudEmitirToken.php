<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Solicitudes;

use App\Dominios\Organizacion\Enums\PlataformaDispositivo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SolicitudEmitirToken extends FormRequest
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
            'correo' => ['required', 'string', 'email', 'max:255'],
            'contrasena' => ['required', 'string', 'max:255'],
            'empresa' => ['nullable', 'uuid'],
            'dispositivo' => ['required', 'array'],
            'dispositivo.identificador' => ['required', 'string', 'min:16', 'max:200'],
            'dispositivo.plataforma' => ['required', Rule::enum(PlataformaDispositivo::class)],
            'dispositivo.nombre' => ['nullable', 'string', 'max:150'],
            'dispositivo.modelo' => ['nullable', 'string', 'max:150'],
            'dispositivo.version_app' => ['nullable', 'string', 'max:40'],
        ];
    }
}
