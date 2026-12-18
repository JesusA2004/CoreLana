<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoDispositivoPush;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

final class DispositivosPushControlador extends ControladorComunicaciones
{
    public function registrar(Request $request, ServicioDispositivosPush $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.dispositivo_push.registrar_propio');
        $datos = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'token_anterior' => ['nullable', 'string', 'max:4096'],
            'plataforma' => ['required', Rule::enum(PlataformaPush::class)],
            'app' => ['required', Rule::enum(AppMovil::class)],
        ]);

        // El dispositivo se toma del token de sesión (nunca de la entrada del cliente).
        $token = $usuario->currentAccessToken();
        $dispositivoId = $token instanceof PersonalAccessToken && $token->getAttribute('dispositivo_id') !== null
            ? (int) $token->getAttribute('dispositivo_id') : null;

        $registro = $this->ejecutar(fn () => $servicio->registrar(
            $usuario,
            $datos['token'],
            PlataformaPush::from($datos['plataforma']),
            AppMovil::from($datos['app']),
            $dispositivoId,
            $datos['token_anterior'] ?? null,
        ));

        return (new RecursoDispositivoPush($registro))->response()->setStatusCode($registro->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Contrato de las apps (POST /api/v1/dispositivos/push): {fcm_token, plataforma, identificador_dispositivo,
     * version_app, app?}. Sin `app` se deduce del usuario: cliente ⇒ app cliente; interno ⇒ app gestor.
     */
    public function registrarApp(Request $request, ServicioDispositivosPush $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.dispositivo_push.registrar_propio');
        $datos = $request->validate([
            'fcm_token' => ['required', 'string', 'min:20', 'max:4096'],
            'plataforma' => ['required', Rule::enum(PlataformaPush::class)],
            'identificador_dispositivo' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'version_app' => ['nullable', 'string', 'max:30'],
            'app' => ['nullable', Rule::enum(AppMovil::class)],
            'token_anterior' => ['nullable', 'string', 'max:4096'],
        ], [
            'fcm_token.required' => 'Falta el token de notificaciones del dispositivo.',
            'plataforma.required' => 'Indica la plataforma del dispositivo (android, ios o web).',
            'identificador_dispositivo.regex' => 'El identificador del dispositivo tiene caracteres no permitidos.',
        ]);
        $app = isset($datos['app']) ? AppMovil::from($datos['app'])
            : (DB::table('users')->where('id', $usuario->id)->value('tipo_usuario') === 'cliente' ? AppMovil::Cliente : AppMovil::Gestor);

        $registro = $this->ejecutar(fn () => $servicio->registrar(
            $usuario,
            $datos['fcm_token'],
            PlataformaPush::from($datos['plataforma']),
            $app,
            $this->dispositivoDelToken($usuario),
            $datos['token_anterior'] ?? null,
            $datos['identificador_dispositivo'] ?? null,
            $datos['version_app'] ?? null,
        ));

        return (new RecursoDispositivoPush($registro))->response()->setStatusCode($registro->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /api/v1/dispositivos/push {fcm_token? , identificador_dispositivo?}: al cerrar sesión. */
    public function eliminarApp(Request $request, ServicioDispositivosPush $servicio): Response
    {
        $usuario = $this->autorizar($request, 'comunicaciones.dispositivo_push.eliminar_propio');
        $datos = $request->validate([
            'fcm_token' => ['nullable', 'required_without:identificador_dispositivo', 'string', 'max:4096'],
            'identificador_dispositivo' => ['nullable', 'string', 'max:120'],
        ], ['fcm_token.required_without' => 'Indica el token o el identificador del dispositivo a dar de baja.']);
        $servicio->eliminarDeApp($usuario, $datos['fcm_token'] ?? null, $datos['identificador_dispositivo'] ?? null);

        return response()->noContent();
    }

    private function dispositivoDelToken(User $usuario): ?int
    {
        $token = $usuario->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->getAttribute('dispositivo_id') !== null
            ? (int) $token->getAttribute('dispositivo_id') : null;
    }

    public function eliminar(Request $request, string $dispositivoPush, ServicioDispositivosPush $servicio): Response
    {
        $usuario = $this->autorizar($request, 'comunicaciones.dispositivo_push.eliminar_propio');
        $registro = DispositivoPush::query()->where('uuid', $dispositivoPush)->where('usuario_id', $usuario->id)->firstOrFail();
        $this->ejecutar(fn () => $servicio->eliminar($usuario, $registro));

        return response()->noContent();
    }
}
