<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Controladores;

use App\Dominios\Fondeo\Enums\EstadoAsignacionCartera;
use App\Dominios\Fondeo\Enums\TipoAsignacionCartera;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Http\Recursos\AsignacionRecurso;
use App\Dominios\Fondeo\Modelos\AsignacionCarteraFondeo;
use App\Dominios\Fondeo\Permisos;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Cartera asignada / cedida en garantía a fuentes de fondeo. La ASIGNACIÓN la invocan Originación /
 * Créditos con AsignadorFuenteFondeo::asignar() (necesita el crédito interno); la API consulta y libera.
 */
final class AsignacionesControlador extends ControladorFondeo
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::ASIGNACION_VER);
        $filtros = $request->validate([
            'fuente_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoAsignacionCartera::class)],
            'tipo' => ['nullable', Rule::enum(TipoAsignacionCartera::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $fuenteId = isset($filtros['fuente_uuid']) ? $this->buscarFuente($filtros['fuente_uuid'])->id : null;

        $asignaciones = AsignacionCarteraFondeo::query()->with('fuente')
            ->when($fuenteId !== null, fn ($q) => $q->where('fuente_fondeo_id', $fuenteId))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->orderByDesc('id')
            ->cursorPaginate($this->porPagina($request));

        return AsignacionRecurso::collection($asignaciones);
    }

    public function liberar(Request $request, string $asignacion, AsignadorFuenteFondeo $asignador): AsignacionRecurso
    {
        self::uuidValido($asignacion);
        $modelo = AsignacionCarteraFondeo::query()->with('fuente')->where('uuid', $asignacion)->first()
            ?? throw ErrorFondeo::noEncontrado('asignacion');
        $usuario = $this->autorizar($request, Permisos::ASIGNACION_LIBERAR, new AmbitoOperacion($modelo->empresa_id, sucursalId: $modelo->sucursal_id));
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
            'fecha' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return new AsignacionRecurso($asignador->liberar($modelo, $datos['motivo'], $usuario->id, $datos['fecha'] ?? null)->load('fuente'));
    }
}
