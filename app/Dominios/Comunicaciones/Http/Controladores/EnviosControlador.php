<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\EstadoEnvio;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoEnvio;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Vista administrativa de envíos (destinos enmascarados).
 */
final class EnviosControlador extends ControladorComunicaciones
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'comunicaciones.envio.ver');
        $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoEnvio::class)],
            'canal' => ['nullable', Rule::enum(CanalNotificacion::class)],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'usuario' => ['nullable', 'uuid'],
            'programacion' => ['nullable', 'uuid'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $usuarioId = $request->filled('usuario') ? (int) (User::query()->where('uuid', $request->string('usuario')->value())->value('id') ?? 0) : null;
        $programacionId = $request->filled('programacion') ? (int) (ProgramacionRecordatorio::query()->where('uuid', $request->string('programacion')->value())->value('id') ?? 0) : null;

        $consulta = EnvioNotificacion::query()->with('notificacion')
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->string('estado')->value()))
            ->when($request->filled('canal'), fn ($q) => $q->where('canal', $request->string('canal')->value()))
            ->when($request->filled('desde'), fn ($q) => $q->where('created_at', '>=', CarbonImmutable::parse($request->string('desde')->value())))
            ->when($request->filled('hasta'), fn ($q) => $q->where('created_at', '<=', CarbonImmutable::parse($request->string('hasta')->value())))
            ->when($usuarioId !== null, fn ($q) => $q->whereHas('notificacion', fn ($n) => $n->where('usuario_id', $usuarioId)))
            ->when($programacionId !== null, fn ($q) => $q->whereHas('notificacion', fn ($n) => $n->where('programacion_id', $programacionId)))
            ->orderByDesc('id');

        return RecursoEnvio::collection($consulta->cursorPaginate($request->integer('por_pagina', 25)));
    }

    public function show(Request $request, string $envio): RecursoEnvio
    {
        $this->autorizar($request, 'comunicaciones.envio.ver');

        return new RecursoEnvio(EnvioNotificacion::query()->with('notificacion')->where('uuid', $envio)->firstOrFail());
    }
}
