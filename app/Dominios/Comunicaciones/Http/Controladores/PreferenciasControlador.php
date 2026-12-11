<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Servicios\ServicioPreferencias;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PreferenciasControlador extends ControladorComunicaciones
{
    public function mostrar(Request $request, ServicioPreferencias $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.preferencia.ver_propio');

        return response()->json(['data' => $servicio->listar($this->contexto->idRequerido(), $usuario->id)]);
    }

    public function actualizar(Request $request, ServicioPreferencias $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.preferencia.editar_propio');
        $hora = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';
        $datos = $request->validate([
            'preferencias' => ['present', 'array', 'max:60'],
            'preferencias.*.categoria' => ['required', Rule::enum(CategoriaNotificacion::class)],
            'preferencias.*.canal' => ['required', Rule::enum(CanalNotificacion::class)],
            'preferencias.*.habilitado' => ['required', 'boolean'],
            'silencio' => ['nullable', 'array'],
            'silencio.inicio' => ['required_with:silencio', $hora],
            'silencio.fin' => ['required_with:silencio', $hora, 'different:silencio.inicio'],
        ]);

        $silencio = false;
        if ($request->has('silencio')) {
            $silencio = isset($datos['silencio']) ? ['inicio' => (string) $datos['silencio']['inicio'], 'fin' => (string) $datos['silencio']['fin']] : null;
        }

        $cambios = [];
        foreach ((array) $datos['preferencias'] as $p) {
            $cambios[] = ['categoria' => (string) $p['categoria'], 'canal' => (string) $p['canal'], 'habilitado' => (bool) $p['habilitado']];
        }
        $this->ejecutar(fn () => $servicio->actualizar($usuario->id, $cambios, $silencio));

        return response()->json(['data' => $servicio->listar($this->contexto->idRequerido(), $usuario->id)]);
    }
}
