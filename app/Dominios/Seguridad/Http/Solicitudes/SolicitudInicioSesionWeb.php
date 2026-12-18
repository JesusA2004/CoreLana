<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Solicitudes;

use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest;

/**
 * Sustituye al LoginRequest de Fortify (enlace en FortifyServiceProvider). Valida la forma de los
 * datos ANTES de cualquier consulta o hash; el campo trampa lleno responde el mensaje genérico.
 */
final class SolicitudInicioSesionWeb extends LoginRequest
{
    protected function prepareForValidation(): void
    {
        if (GuardiaInicioSesion::trampaLlena($this)) {
            GuardiaInicioSesion::registrarTrampa($this, 'web');

            throw ValidationException::withMessages([Fortify::username() => [trans('auth.failed')]]);
        }

        if ($this->has(Fortify::username())) {
            $this->merge([Fortify::username() => GuardiaInicioSesion::normalizarCorreo($this->input(Fortify::username()))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return GuardiaInicioSesion::reglas(Fortify::username(), 'password') + [
            'remember' => ['sometimes'],
        ];
    }
}
