<?php

namespace App\Nucleo\Observabilidad;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware de correlation ID: acepta X-Correlation-Id válido o genera uno,
 * lo propaga a logs (Context), jobs (Context se serializa con el job) y la respuesta.
 */
final class Correlacion
{
    public const CABECERA = 'X-Correlation-Id';

    public static function id(): ?string
    {
        $id = Context::get('id_correlacion');

        return is_string($id) ? $id : null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $recibido = (string) $request->headers->get(self::CABECERA, '');
        $id = preg_match('/^[A-Za-z0-9\-_.]{8,64}$/', $recibido) ? $recibido : (string) Str::uuid7();

        Context::add('id_correlacion', $id);
        Context::add('instancia', (string) config('corelana.instancia'));

        /** @var Response $respuesta */
        $respuesta = $next($request);
        $respuesta->headers->set(self::CABECERA, $id);

        return $respuesta;
    }
}
