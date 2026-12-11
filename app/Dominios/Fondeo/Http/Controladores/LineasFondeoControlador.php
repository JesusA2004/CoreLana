<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Controladores;

use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Http\Recursos\LineaFondeoRecurso;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Permisos;
use App\Dominios\Fondeo\Servicios\ServicioFuentesFondeo;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Líneas de fondeo de una fuente (monto autorizado, dispuesto, disponible derivado, vigencia).
 */
final class LineasFondeoControlador extends ControladorFondeo
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::LINEA_VER);
        $filtros = $request->validate([
            'fuente_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoLineaFondeo::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $fuenteId = isset($filtros['fuente_uuid']) ? ($this->buscarFuente($filtros['fuente_uuid'])->id) : null;

        $lineas = LineaFondeo::query()->with('fuente')
            ->when($fuenteId !== null, fn ($q) => $q->where('fuente_fondeo_id', $fuenteId))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderBy('id')
            ->cursorPaginate($this->porPagina($request));

        return LineaFondeoRecurso::collection($lineas);
    }

    public function show(Request $request, string $linea): LineaFondeoRecurso
    {
        $this->autorizar($request, Permisos::LINEA_VER);

        return new LineaFondeoRecurso($this->buscarLinea($linea));
    }

    public function store(Request $request, string $fuente, ServicioFuentesFondeo $servicio): JsonResponse
    {
        $datos = $request->validate([
            'monto_autorizado' => ['required', ...self::REGLA_MONTO, 'not_regex:/^0+(\.0+)?$/'],
            'vigente_desde' => ['required', 'date_format:Y-m-d'],
            'vigente_hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:vigente_desde'],
            'revolvente' => ['sometimes', 'boolean'],
            'tasa_anual' => ['sometimes', 'nullable', ...self::REGLA_TASA],
            'contrato' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);
        $usuario = $this->autorizar($request, Permisos::LINEA_CREAR, null, Decimal::monto($datos['monto_autorizado']));
        $modelo = $this->buscarFuente($fuente);

        return $this->idempotente($request, 'fondeo.linea.crear', $datos + ['fuente' => $fuente], function () use ($servicio, $modelo, $datos, $usuario, $request) {
            $linea = $servicio->crearLinea($modelo, $datos, $usuario->id);

            return [(new LineaFondeoRecurso($linea->load('fuente')))->toArray($request), $linea];
        });
    }

    public function estado(Request $request, string $linea, ServicioFuentesFondeo $servicio): LineaFondeoRecurso
    {
        $this->autorizar($request, Permisos::LINEA_CAMBIAR_ESTADO);
        $modelo = $this->buscarLinea($linea);
        $datos = $request->validate([
            'estado' => ['required', Rule::enum(EstadoLineaFondeo::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        return new LineaFondeoRecurso($servicio->cambiarEstadoLinea($modelo, EstadoLineaFondeo::from($datos['estado']), $datos['motivo'])->load('fuente'));
    }
}
