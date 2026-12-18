<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Solicitudes;

use App\Dominios\Seguridad\Http\Autenticacion\RespuestaRecuperacionGenerica;
use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Sustituye al SendPasswordResetLinkRequest de Fortify: forma del correo sin consultas y campo
 * trampa (un bot recibe la misma respuesta genérica que una persona, sin enviar nada).
 */
final class SolicitudRecuperarContrasena extends SendPasswordResetLinkRequest
{
    protected function prepareForValidation(): void
    {
        if (GuardiaInicioSesion::trampaLlena($this)) {
            GuardiaInicioSesion::registrarTrampa($this, 'recuperacion');

            throw new HttpResponseException((new RespuestaRecuperacionGenerica)->toResponse($this));
        }

        if ($this->has(Fortify::email())) {
            $this->merge([Fortify::email() => GuardiaInicioSesion::normalizarCorreo($this->input(Fortify::email()))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            Fortify::email() => ['bail', 'required', 'string', 'max:'.GuardiaInicioSesion::CORREO_MAXIMO, 'email:rfc'],
        ];
    }
}
