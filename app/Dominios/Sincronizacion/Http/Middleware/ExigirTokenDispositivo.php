<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Middleware;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * El protocolo del dispositivo exige un token Sanctum ligado a un dispositivo (la validez del dispositivo ya la
 * comprobó EstablecerContextoEmpresa: revocado/bloqueado ⇒ 401 y token borrado).
 */
final class ExigirTokenDispositivo
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $token = $usuario instanceof User ? $usuario->currentAccessToken() : null;

        if (! $token instanceof PersonalAccessToken || $token->getAttribute('dispositivo_id') === null) {
            throw new ExcepcionApi(403, 'sincronizacion.token_sin_dispositivo', 'La sincronización exige un token emitido para un dispositivo.');
        }

        return $next($request);
    }
}
