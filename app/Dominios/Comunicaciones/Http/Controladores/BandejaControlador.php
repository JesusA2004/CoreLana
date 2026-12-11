<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Bandeja in-app del usuario autenticado (solo sus notificaciones, en la empresa en contexto).
 */
final class BandejaControlador extends ControladorComunicaciones
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $usuario = $this->autorizar($request, 'comunicaciones.notificacion.ver_propio');
        $request->validate([
            'solo_no_leidas' => ['nullable', 'boolean'],
            'categoria' => ['nullable', Rule::enum(CategoriaNotificacion::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $consulta = Notificacion::query()
            ->where('usuario_id', $usuario->id)
            ->where('visible_en_bandeja', true)
            ->when($request->boolean('solo_no_leidas'), fn ($q) => $q->whereNull('leida_en'))
            ->when($request->filled('categoria'), fn ($q) => $q->where('categoria', $request->string('categoria')->value()))
            ->orderByDesc('id');

        return RecursoNotificacion::collection($consulta->cursorPaginate($request->integer('por_pagina', 25)));
    }

    public function conteo(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.notificacion.ver_propio');
        $noLeidas = Notificacion::query()->where('usuario_id', $usuario->id)->where('visible_en_bandeja', true)->whereNull('leida_en')->count();

        return response()->json(['data' => ['no_leidas' => $noLeidas]]);
    }

    public function marcarLeida(Request $request, string $notificacion): RecursoNotificacion
    {
        $usuario = $this->autorizar($request, 'comunicaciones.notificacion.marcar_leida_propio');
        $registro = Notificacion::query()->where('uuid', $notificacion)->where('usuario_id', $usuario->id)->where('visible_en_bandeja', true)->firstOrFail();
        if ($registro->leida_en === null) {
            $registro->forceFill(['leida_en' => CarbonImmutable::now()])->save();
        }

        return new RecursoNotificacion($registro);
    }

    public function marcarTodas(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.notificacion.marcar_leida_propio');
        $ahora = CarbonImmutable::now();
        $marcadas = Notificacion::query()->where('usuario_id', $usuario->id)->where('visible_en_bandeja', true)->whereNull('leida_en')
            ->update(['leida_en' => $ahora, 'updated_at' => $ahora]);

        return response()->json(['data' => ['marcadas' => $marcadas]]);
    }
}
