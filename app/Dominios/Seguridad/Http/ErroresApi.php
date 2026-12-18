<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Nucleo\Idempotencia\ConflictoIdempotencia;
use App\Nucleo\Observabilidad\Correlacion;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Sobre de error uniforme de la API (docs/api.md, "Errores"):
 *
 *   { "error": { "codigo": "validacion", "mensaje": "...", "detalles": {...}|null, "id_correlacion": "...",
 *                "errores": {campo: [mensajes]} (solo 422), "folio": "..." (solo 500) } }
 *
 * `mensaje` siempre es español claro para personas (CLAUDE.md, "Mensajes para personas, no para
 * técnicos"); `codigo` es estable para las apps. Un error inesperado nunca expone el texto de la
 * excepción: responde 500 con un folio (id de correlación) para soporte.
 *
 * Registro (bootstrap/app.php → withExceptions):  ErroresApi::registrar($exceptions);
 */
final class ErroresApi
{
    public const MENSAJE_INTERNO = 'Algo no salió bien de nuestro lado. Ya quedó registrado; intenta de nuevo en un momento.';

    /** Textos por estado HTTP cuando la excepción no trae un mensaje propio en español. */
    private const MENSAJES_POR_ESTADO = [
        400 => 'No pudimos procesar la solicitud. Revisa los datos e intenta de nuevo.',
        401 => 'Tu sesión terminó. Inicia sesión de nuevo.',
        402 => 'La suscripción de la empresa no está al corriente. Habla con tu administrador.',
        403 => 'No tienes permiso para hacer esto. Si lo necesitas, pídeselo a tu administrador.',
        404 => 'No encontramos lo que buscas. Puede que se haya borrado o que el enlace esté mal.',
        405 => 'Esta acción no está disponible aquí.',
        408 => 'La solicitud tardó demasiado. Intenta de nuevo.',
        409 => 'Alguien más cambió esta información al mismo tiempo. Recarga e intenta de nuevo.',
        413 => 'El archivo o los datos son demasiado grandes.',
        415 => 'El tipo de archivo no está permitido.',
        419 => 'La página estuvo abierta mucho tiempo. Recárgala e intenta de nuevo.',
        422 => 'Revisa los datos marcados.',
        423 => 'Este registro está en uso. Intenta de nuevo en un momento.',
        429 => 'Hiciste demasiados intentos. Espera un momento y vuelve a intentarlo.',
        503 => 'Estamos dando mantenimiento al sistema. Intenta de nuevo en unos minutos.',
    ];

    private const CODIGOS_POR_ESTADO = [
        400 => 'solicitud_invalida', 401 => 'no_autenticado', 402 => 'pago_requerido', 403 => 'no_autorizado',
        404 => 'no_encontrado', 405 => 'metodo_no_permitido', 408 => 'tiempo_agotado', 409 => 'conflicto',
        413 => 'contenido_demasiado_grande', 415 => 'tipo_no_soportado', 419 => 'sesion_expirada',
        422 => 'validacion', 423 => 'bloqueado', 429 => 'demasiadas_solicitudes', 503 => 'mantenimiento',
    ];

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
            // Respuestas ya construidas (limitadores, Responsable): Laravel las entrega tal cual.
            $e instanceof HttpResponseException, $e instanceof Responsable => null,
            $e instanceof ValidationException => self::validacion($e),
            $e instanceof AutorizacionDenegada => self::respuesta(403, $e->motivo, $e->getMessage()),
            $e instanceof AuthorizationException => self::respuesta(403, 'no_autorizado', self::MENSAJES_POR_ESTADO[403]),
            $e instanceof AuthenticationException => self::respuesta(401, 'no_autenticado', self::MENSAJES_POR_ESTADO[401]),
            $e instanceof SinContextoEmpresa => self::respuesta(403, 'sin_contexto_empresa', 'Elige la empresa con la que vas a trabajar.'),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => self::respuesta(404, 'no_encontrado', self::MENSAJES_POR_ESTADO[404]),
            $e instanceof ThrottleRequestsException => self::limite($e),
            $e instanceof ConflictoIdempotencia => self::respuesta(409, 'conflicto_idempotencia', $e->getMessage()),
            $e instanceof MethodNotAllowedHttpException => self::respuesta(405, 'metodo_no_permitido', self::MENSAJES_POR_ESTADO[405], null, $e->getHeaders()),
            $e instanceof HttpExceptionInterface => self::http($e),
            default => self::interno($e),
        };
    }

    /**
     * 422: además del sobre estándar conserva `message` y `errors` en la raíz, el formato
     * de validación de Laravel que esperan los clientes (formularios Inertia/SDKs). `error.errores`
     * trae los mensajes por campo para que la UI marque cada campo.
     */
    private static function validacion(ValidationException $e): JsonResponse
    {
        $errores = $e->errors();
        $mensaje = $e->getMessage() !== '' ? $e->getMessage() : self::MENSAJES_POR_ESTADO[422];
        $datos = self::sobre('validacion', $mensaje, $errores);
        $datos['error']['errores'] = $errores;

        return new JsonResponse(['message' => $mensaje, 'errors' => $errores] + $datos, $e->status);
    }

    private static function limite(ThrottleRequestsException $e): JsonResponse
    {
        $cabeceras = $e->getHeaders();
        $segundos = isset($cabeceras['Retry-After']) ? max(1, (int) $cabeceras['Retry-After']) : null;
        $mensaje = $segundos === null ? self::MENSAJES_POR_ESTADO[429] : self::esperaDe($segundos);

        return self::respuesta(429, 'demasiadas_solicitudes', $mensaje, $segundos === null ? null : ['reintentar_en_segundos' => $segundos], $cabeceras);
    }

    /** "Espera N segundos/minutos y vuelve a intentarlo." */
    public static function esperaDe(int $segundos): string
    {
        return $segundos >= 120
            ? __('auth.throttle_minutes', ['minutes' => (int) ceil($segundos / 60)])
            : __('auth.throttle', ['seconds' => max(1, $segundos)]);
    }

    private static function http(HttpExceptionInterface $e): JsonResponse
    {
        $estado = $e->getStatusCode();

        if ($estado >= 500 && $estado !== 503) {
            return self::interno($e);
        }

        $original = $e->getMessage();
        // Mensajes del framework en inglés ("CSRF token mismatch.", "Invalid signature.") se traducen
        // con lang/es.json; un mensaje vacío usa el texto por estado. Los mensajes propios ya vienen en español.
        $mensaje = match (true) {
            $original === '' => self::MENSAJES_POR_ESTADO[$estado] ?? self::MENSAJES_POR_ESTADO[400],
            Lang::has($original) => (string) __($original),
            default => $original,
        };

        return self::respuesta($estado, self::CODIGOS_POR_ESTADO[$estado] ?? 'error_http', $mensaje, null, $e->getHeaders());
    }

    /**
     * Error inesperado: mensaje amable + folio. El texto técnico solo se agrega en `depuracion`
     * cuando APP_DEBUG está activo (desarrollo local); nunca en producción.
     */
    private static function interno(Throwable $e): JsonResponse
    {
        $datos = self::sobre('error_interno', self::MENSAJE_INTERNO);
        $datos['error']['folio'] = $datos['error']['id_correlacion'];

        if (config('app.debug') === true) {
            $datos['depuracion'] = ['excepcion' => $e::class, 'mensaje' => $e->getMessage(), 'archivo' => $e->getFile().':'.$e->getLine()];
        }

        return new JsonResponse($datos, 500);
    }

    /**
     * @param  array<string, mixed>|null  $detalles
     * @param  array<string, mixed>  $cabeceras
     */
    public static function respuesta(int $estado, string $codigo, string $mensaje, ?array $detalles = null, array $cabeceras = []): JsonResponse
    {
        $datos = self::sobre($codigo, $mensaje, $detalles);

        if ($estado >= 500) {
            $datos['error']['folio'] = $datos['error']['id_correlacion'];
        }

        return new JsonResponse($datos, $estado, $cabeceras);
    }

    /**
     * @param  array<string, mixed>|null  $detalles
     * @return array{error: array<string, mixed>}
     */
    private static function sobre(string $codigo, string $mensaje, ?array $detalles = null): array
    {
        return [
            'error' => [
                'codigo' => $codigo,
                'mensaje' => $mensaje,
                'detalles' => $detalles,
                'id_correlacion' => Correlacion::id(),
            ],
        ];
    }
}
