<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Middleware;

use App\Nucleo\Observabilidad\Correlacion;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Debe ir PRIMERO en el grupo de Sincronización (antes de auth:sanctum y del contexto de empresa).
 *
 * Si la solicitud termina en 401/403 (token inválido o borrado, dispositivo revocado/bloqueado, usuario sin acceso
 * a la empresa, sin permiso) registra el intento en intentos_rechazados_sincronizacion: empresa/usuario/dispositivo
 * del token (leídos ANTES de que la autenticación lo borre), huella SHA-256 del token, ruta, IP y cuántas
 * operaciones traía. Nunca la carga ni datos personales (ADR 0006 §2).
 *
 * Implementa la interfaz marcadora AuthenticatesRequests para que el ordenamiento por prioridad de Laravel la
 * trate como middleware de autenticación: así se conserva ANTES de auth:sanctum (si no, SubstituteBindings del
 * grupo api hace que auth y el contexto de empresa se muevan delante y sus 401 no pasarían por aquí).
 */
final class RegistrarIntentoRechazado implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->token($request);

        /** @var Response $respuesta */
        $respuesta = $next($request);

        if (in_array($respuesta->getStatusCode(), [401, 403], true)) {
            $this->registrar($request, $respuesta, $token);
        }

        return $respuesta;
    }

    /**
     * @return array{huella: string|null, fila: object|null}
     */
    private function token(Request $request): array
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return ['huella' => null, 'fila' => null];
        }

        $fila = null;
        if (str_contains($bearer, '|')) {
            [$id, $secreto] = explode('|', $bearer, 2);
            if (ctype_digit($id)) {
                $candidata = DB::table('personal_access_tokens')->where('id', (int) $id)
                    ->first(['id', 'token', 'tokenable_id', 'empresa_id', 'dispositivo_id']);
                if ($candidata !== null && hash_equals((string) $candidata->token, hash('sha256', $secreto))) {
                    $fila = $candidata;
                }
            }
        }

        return ['huella' => hash('sha256', $bearer), 'fila' => $fila];
    }

    /**
     * @param  array{huella: string|null, fila: object|null}  $token
     */
    private function registrar(Request $request, Response $respuesta, array $token): void
    {
        try {
            $cuerpo = json_decode((string) $respuesta->getContent(), true);
            $codigo = is_array($cuerpo) ? ($cuerpo['error']['codigo'] ?? null) : null;
            $operaciones = $request->input('operaciones');
            $fila = $token['fila'];

            DB::table('intentos_rechazados_sincronizacion')->insert([
                'empresa_id' => $fila->empresa_id ?? null,
                'usuario_id' => $fila->tokenable_id ?? null,
                'dispositivo_id' => $fila->dispositivo_id ?? null,
                'token_id' => $fila->id ?? null,
                'huella_token' => $token['huella'],
                'estado_http' => $respuesta->getStatusCode(),
                'codigo' => is_string($codigo) ? mb_substr($codigo, 0, 80) : null,
                'metodo' => $request->method(),
                'ruta' => mb_substr($request->path(), 0, 200),
                'operaciones_en_lote' => is_array($operaciones) ? count($operaciones) : null,
                'ip' => $request->ip(),
                'agente_usuario' => mb_substr((string) $request->userAgent(), 0, 300),
                'id_correlacion' => Correlacion::id(),
                'ocurrido_en' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
