<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Autenticacion;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Misma respuesta al pedir el enlace de recuperación exista o no el correo, y aunque el broker lo
 * haya limitado: nunca revela si una cuenta está registrada.
 */
final class RespuestaRecuperacionGenerica implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public function __construct(public readonly string $status = '') {}

    public function toResponse($request): Response
    {
        $mensaje = trans('passwords.sent');

        return $request->wantsJson()
            ? new JsonResponse(['message' => $mensaje], 200)
            : back()->with('status', $mensaje);
    }
}
