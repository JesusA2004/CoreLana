<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoDispositivoPush;
use App\Dominios\Comunicaciones\Modelos\DispositivoPush;
use App\Dominios\Comunicaciones\Servicios\ServicioDispositivosPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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

    public function eliminar(Request $request, string $dispositivoPush, ServicioDispositivosPush $servicio): Response
    {
        $usuario = $this->autorizar($request, 'comunicaciones.dispositivo_push.eliminar_propio');
        $registro = DispositivoPush::query()->where('uuid', $dispositivoPush)->where('usuario_id', $usuario->id)->firstOrFail();
        $this->ejecutar(fn () => $servicio->eliminar($usuario, $registro));

        return response()->noContent();
    }
}
