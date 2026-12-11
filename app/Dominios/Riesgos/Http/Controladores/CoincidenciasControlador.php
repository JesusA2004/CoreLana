<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Enums\EstadoCoincidencia;
use App\Dominios\Riesgos\Modelos\CoincidenciaLista;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\RevisionCoincidencias;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Bandeja de revisión de coincidencias con listas de control.
 */
final class CoincidenciasControlador extends ControladorRiesgos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::COINCIDENCIA_VER);
        $f = $request->validate([
            'estado' => ['nullable', Rule::in(EstadoCoincidencia::valores())],
            'persona_uuid' => ['nullable', 'uuid'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $personaId = isset($f['persona_uuid']) ? $this->persona($f['persona_uuid'])->id : null;
        $pagina = CoincidenciaLista::query()->with(['persona', 'lista', 'registro'])
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($personaId !== null, fn ($q) => $q->where('persona_id', $personaId))
            ->orderByDesc('similitud')->orderByDesc('id')->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => PrecargaUuids::lista($pagina->items(), ['bloqueo_persona_id' => 'bloqueos_personas'], fn (CoincidenciaLista $c) => Presentador::coincidencia($c)),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $coincidencia): JsonResponse
    {
        $this->autorizar($request, Permisos::COINCIDENCIA_VER);

        return response()->json(['data' => Presentador::coincidencia($this->buscar($coincidencia))]);
    }

    public function revisar(Request $request, string $coincidencia, RevisionCoincidencias $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::COINCIDENCIA_REVISAR);
        $datos = $request->validate([
            'decision' => ['required', Rule::in([EstadoCoincidencia::Descartada->value, EstadoCoincidencia::Confirmada->value])],
            'comentario' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $servicio->revisar($this->buscar($coincidencia), EstadoCoincidencia::from($datos['decision']), $datos['comentario'], $usuario->id);

        return response()->json(['data' => Presentador::coincidencia($this->buscar($coincidencia))]);
    }

    private function buscar(string $uuid): CoincidenciaLista
    {
        return $this->porUuid(CoincidenciaLista::class, $uuid, 'coincidencia', fn ($q) => $q->with(['persona', 'lista', 'registro']));
    }
}
