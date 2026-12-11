<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Enums\EstadoAlerta;
use App\Dominios\Riesgos\Enums\TipoAlertaRiesgo;
use App\Dominios\Riesgos\Modelos\AlertaRiesgo;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\GeneradorAlertasRiesgo;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AlertasRiesgoControlador extends ControladorRiesgos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::ALERTA_VER);
        $f = $request->validate([
            'estado' => ['nullable', Rule::in(EstadoAlerta::valores())],
            'tipo' => ['nullable', Rule::in(TipoAlertaRiesgo::valores())],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $pagina = AlertaRiesgo::query()
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($f['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->orderByDesc('id')->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => PrecargaUuids::lista($pagina->items(), ['persona_id' => 'personas'], fn (AlertaRiesgo $a) => Presentador::alerta($a)),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function atender(Request $request, string $alerta, GeneradorAlertasRiesgo $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::ALERTA_ATENDER);
        $datos = $request->validate([
            'estado' => ['required', Rule::in([EstadoAlerta::Atendida->value, EstadoAlerta::Descartada->value])],
            'comentario' => ['required', 'string', 'max:1000'],
        ]);
        $modelo = $this->porUuid(AlertaRiesgo::class, $alerta, 'alerta');

        return response()->json(['data' => Presentador::alerta($servicio->atender($modelo, EstadoAlerta::from($datos['estado']), $datos['comentario'], $usuario->id))]);
    }
}
