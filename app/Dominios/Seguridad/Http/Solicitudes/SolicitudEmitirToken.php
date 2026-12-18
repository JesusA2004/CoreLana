<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Solicitudes;

use App\Dominios\Organizacion\Enums\PlataformaDispositivo;
use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Login de apps. Las reglas de correo/contraseña son las mismas del login web y se evalúan sin
 * consultar la base (GuardiaInicioSesion::reglas()).
 */
final class SolicitudEmitirToken extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('correo')) {
            $this->merge(['correo' => GuardiaInicioSesion::normalizarCorreo($this->input('correo'))]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return GuardiaInicioSesion::reglas('correo', 'contrasena') + [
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
