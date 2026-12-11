<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Nucleo\Idempotencia\ConflictoIdempotencia;
use App\Nucleo\Observabilidad\Correlacion;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Sobre de error uniforme de la API (docs/api.md, "Errores"):
 *
 *   { "error": { "codigo": "validacion", "mensaje": "...", "detalles": {...}|null, "id_correlacion": "..." } }
 *
 * Registro (bootstrap/app.php → withExceptions):  ErroresApi::registrar($exceptions);
 */
final class ErroresApi
{
    public static function registrar(Exceptions $exceptions): void
    {
        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return self::desdeExcepcion($e);
        });
    }

    public static function desdeExcepcion(Throwable $e): ?JsonResponse
    {
        // Laravel convierte AuthorizationException en AccessDeniedHttpException antes de los callbacks
        // de render: se recupera la original para conservar el código de motivo del Autorizador.
        if ($e instanceof HttpExceptionInterface && $e->getPrevious() instanceof AuthorizationException) {
            $e = $e->getPrevious();
        }

        return match (true) {
            $e instanceof ValidationException => self::validacion($e),
            $e instanceof AutorizacionDenegada => self::respuesta(403, $e->motivo, $e->getMessage()),
            $e instanceof AuthorizationException => self::respuesta(403, 'no_autorizado', 'No autorizado para realizar esta operación.'),
            $e instanceof AuthenticationException => self::respuesta(401, 'no_autenticado', 'Se requiere autenticación.'),
            $e instanceof SinContextoEmpresa => self::respuesta(403, 'sin_contexto_empresa', 'No hay empresa activa para la operación.'),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::respuesta(404, 'no_encontrado', 'Recurso no encontrado.'),
            $e instanceof ThrottleRequestsException => self::respuesta(429, 'demasiadas_solicitudes', 'Demasiadas solicitudes; intente más tarde.'),
            $e instanceof ConflictoIdempotencia => self::respuesta(409, 'conflicto_idempotencia', $e->getMessage()),
            $e instanceof HttpExceptionInterface => self::respuesta($e->getStatusCode(), 'error_http', $e->getMessage() !== '' ? $e->getMessage() : 'Error en la solicitud.'),
            default => null,
        };
    }

    /**
     * 422: además del sobre estándar conserva `message` y `errors` en la raíz, el formato
     * de validación de Laravel que esperan los clientes (formularios Inertia/SDKs).
     */
    private static function validacion(ValidationException $e): JsonResponse
    {
        $respuesta = self::respuesta(422, 'validacion', 'Los datos enviados no son válidos.', $e->errors());
        $datos = $respuesta->getData(true);

        return new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors()] + $datos, 422);
    }

    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public static function respuesta(int $estado, string $codigo, string $mensaje, ?array $detalles = null): JsonResponse
    {
        return new JsonResponse([
            'error' => [
                'codigo' => $codigo,
                'mensaje' => $mensaje,
                'detalles' => $detalles,
                'id_correlacion' => Correlacion::id(),
            ],
        ], $estado);
    }
}
