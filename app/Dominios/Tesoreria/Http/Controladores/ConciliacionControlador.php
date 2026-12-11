<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Http\Recursos\ConciliacionRecurso;
use App\Dominios\Tesoreria\Http\Recursos\MovimientoRecurso;
use App\Dominios\Tesoreria\Modelos\ConciliacionBancaria;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ConciliadorBancario;
use App\Dominios\Tesoreria\Servicios\ServicioMovimientos;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ConciliacionControlador extends ControladorTesoreria
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);
        $f = $request->validate([
            'cuenta' => ['nullable', 'uuid'],
            'estado' => ['nullable', 'in:conciliado,deshecha,excepcion,resuelta'],
            'por_pagina' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $conciliaciones = ConciliacionBancaria::query()->with(['partidas.movimientoBancario', 'movimientoBancario'])
            ->when($f['cuenta'] ?? null, fn ($q, $v) => $q->whereIn('cuenta_bancaria_id', CuentaBancaria::query()->where('uuid', $v)->select('id')))
            ->when($f['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 50));

        return ConciliacionRecurso::collection($conciliaciones);
    }

    public function pendientes(Request $request, ConciliadorBancario $conciliador, ServicioMovimientos $movimientos): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);
        $f = $request->validate(['cuenta' => ['nullable', 'uuid'], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'], 'por_pagina' => ['nullable', 'integer', 'between:1,500']]);
        $cuenta = isset($f['cuenta']) ? CuentaBancaria::query()->where('uuid', $f['cuenta'])->firstOrFail() : null;

        $pagina = $conciliador->pendientesDeConciliar($cuenta, $this->fecha($f['desde'] ?? null), $this->fecha($f['hasta'] ?? null))
            ->with('cuentaBancaria')->orderBy('fecha_valor')->orderBy('id')->cursorPaginate((int) ($f['por_pagina'] ?? 100));
        $request->attributes->set('tesoreria.estados', $movimientos->estados(array_map(fn ($m) => $m->id, $pagina->items())));

        return MovimientoRecurso::collection($pagina);
    }

    public function excepciones(Request $request, ConciliadorBancario $conciliador): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);
        $f = $request->validate(['cuenta' => ['nullable', 'uuid']]);
        $cuenta = isset($f['cuenta']) ? CuentaBancaria::query()->where('uuid', $f['cuenta'])->firstOrFail() : null;

        return ConciliacionRecurso::collection($conciliador->excepciones($cuenta)->with('movimientoBancario')->orderBy('id')->get());
    }

    public function ejecutar(Request $request, ConciliadorBancario $conciliador): JsonResponse
    {
        $this->autorizar($request, Permisos::CONCILIACION_EJECUTAR);
        $f = $request->validate(['cuenta' => ['required', 'uuid'], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d']]);
        $cuenta = CuentaBancaria::query()->where('uuid', $f['cuenta'])->firstOrFail();

        return response()->json(['data' => $conciliador->ejecutarAutomatica($cuenta, $this->fecha($f['desde'] ?? null), $this->fecha($f['hasta'] ?? null))]);
    }

    public function manual(Request $request, ConciliadorBancario $conciliador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONCILIACION_MANUAL);
        $datos = $request->validate([
            'movimientos' => ['required', 'array', 'min:1', 'max:200'],
            'movimientos.*' => ['uuid'],
            'operaciones' => ['required', 'array', 'min:1', 'max:200'],
            'operaciones.*.tipo' => ['required', 'string', 'max:40'],
            'operaciones.*.uuid' => ['required', 'uuid'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->idempotente($request, 'tesoreria.conciliacion.manual', $datos, function () use ($conciliador, $datos, $usuario, $request) {
            $c = $conciliador->conciliarManual(array_values($datos['movimientos']), array_values($datos['operaciones']), $usuario->id, $datos['motivo'] ?? null);

            return [['data' => (new ConciliacionRecurso($c->load(['partidas.movimientoBancario', 'movimientoBancario'])))->toArray($request)], $c];
        });
    }

    public function deshacer(Request $request, ConciliacionBancaria $conciliacion, ConciliadorBancario $conciliador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONCILIACION_DESHACER);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->idempotente($request, 'tesoreria.conciliacion.deshacer', $datos + ['conciliacion' => $conciliacion->uuid], function () use ($conciliador, $conciliacion, $datos, $usuario, $request) {
            $c = $conciliador->deshacer($conciliacion, $datos['motivo'], $usuario->id);

            return [['data' => (new ConciliacionRecurso($c->load(['partidas.movimientoBancario', 'movimientoBancario'])))->toArray($request)], $c];
        }, 200);
    }

    private function fecha(?string $valor): ?CarbonImmutable
    {
        return $valor !== null ? (CarbonImmutable::createFromFormat('!Y-m-d', $valor) ?: null) : null;
    }
}
