<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Autenticacion;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Respuesta de inicio de sesión web (Fortify), también tras el segundo paso opcional.
 * Lleva a la persona a donde iba antes de que se le pidiera iniciar sesión (`url.intended`),
 * solo si es una ruta de esta misma aplicación; si no, al inicio (`fortify.home`).
 *
 * JSON (`Accept: application/json`): `{"data": {"redireccion": "/creditos/...", "dos_pasos": false}, "two_factor": false}` (`two_factor` por compatibilidad con Fortify).
 */
final class RespuestaInicioSesion implements LoginResponse, TwoFactorLoginResponse
{
    public function toResponse($request): Response
    {
        $destino = self::destino($request);

        return $request->wantsJson()
            ? new JsonResponse(['data' => ['redireccion' => $destino, 'dos_pasos' => false], 'two_factor' => false], 200)
            : redirect()->to($destino);
    }

    /** Ruta relativa segura a la que se redirige (consume `url.intended` de la sesión). */
    public static function destino(Request $request): string
    {
        $inicio = (string) Fortify::redirects('login', config('fortify.home', '/dashboard'));
        $pretendida = $request->hasSession() ? $request->session()->pull('url.intended') : null;

        return is_string($pretendida) ? (self::rutaLocal($pretendida, $request) ?? $inicio) : $inicio;
    }

    /** Convierte una URL a ruta local; null si apunta a otro host o es ambigua (//host, \\host). */
    private static function rutaLocal(string $url, Request $request): ?string
    {
        $url = trim($url);
        if ($url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }
        $partes = parse_url($url);
        if ($partes === false) {
            return null;
        }
        if (isset($partes['host']) && strcasecmp($partes['host'], $request->getHost()) !== 0) {
            return null;
        }
        if (! isset($partes['host']) && (isset($partes['scheme']) || str_starts_with($url, '//'))) {
            return null;
        }
        $ruta = $partes['path'] ?? '/';
        if (! str_starts_with($ruta, '/') || str_starts_with($ruta, '//')) {
            return null;
        }
        // Nunca regresar a pantallas de autenticación ni a peticiones de API.
        if (preg_match('#^/(login|logout|api/|two-factor-challenge|forgot-password|reset-password)#', $ruta) === 1) {
            return null;
        }

        return $ruta.(isset($partes['query']) ? '?'.$partes['query'] : '').(isset($partes['fragment']) ? '#'.$partes['fragment'] : '');
    }
}
