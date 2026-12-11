<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Http\Recursos\MovimientoRecurso;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ConciliadorBancario;
use App\Dominios\Tesoreria\Servicios\ServicioMovimientos;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class MovimientosControlador extends ControladorTesoreria
{
    /** Listado con paginación por cursor y filtros (cuenta, fechas, origen, sentido, referencia, estado de conciliación). */
    public function index(Request $request, ServicioMovimientos $servicio, ConciliadorBancario $conciliador): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::MOVIMIENTO_VER);
        $f = $request->validate([
            'cuenta' => ['nullable', 'uuid'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'origen' => ['nullable', 'in:estado_cuenta,manual,sistema'],
            'sentido' => ['nullable', 'in:cargo,abono'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'estado_cuenta' => ['nullable', 'uuid'],
            'estado_conciliacion' => ['nullable', 'in:pendiente'],
            'por_pagina' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $consulta = ($f['estado_conciliacion'] ?? null) === 'pendiente' ? $conciliador->pendientesDeConciliar() : MovimientoBancario::query();
        $movimientos = $consulta->with('cuentaBancaria')
            ->when($f['cuenta'] ?? null, fn (Builder $q, $v) => $q->whereIn('cuenta_bancaria_id', CuentaBancaria::query()->where('uuid', $v)->select('id')))
            ->when($f['desde'] ?? null, fn (Builder $q, $v) => $q->where('fecha_valor', '>=', $v))
            ->when($f['hasta'] ?? null, fn (Builder $q, $v) => $q->where('fecha_valor', '<=', $v))
            ->when($f['origen'] ?? null, fn (Builder $q, $v) => $q->where('origen', $v))
            ->when(($f['sentido'] ?? null) === 'abono', fn (Builder $q) => $q->where('abono', '>', 0))
            ->when(($f['sentido'] ?? null) === 'cargo', fn (Builder $q) => $q->where('cargo', '>', 0))
            ->when($f['referencia'] ?? null, fn (Builder $q, $v) => $q->where('referencia_normalizada', MovimientoBancario::normalizarReferencia($v)))
            ->when($f['estado_cuenta'] ?? null, fn (Builder $q, $v) => $q->whereIn('estado_cuenta_id', EstadoCuentaBancario::query()->where('uuid', $v)->select('id')))
            ->orderByDesc('fecha_valor')
            ->orderByDesc('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 100));

        $request->attributes->set('tesoreria.estados', $servicio->estados(array_map(fn (MovimientoBancario $m) => $m->id, $movimientos->items())));

        return MovimientoRecurso::collection($movimientos);
    }

    public function show(Request $request, MovimientoBancario $movimiento, ServicioMovimientos $servicio): MovimientoRecurso
    {
        $this->autorizar($request, Permisos::MOVIMIENTO_VER);
        $request->attributes->set('tesoreria.estados', $servicio->estados([$movimiento->id]));

        return new MovimientoRecurso($movimiento->load('cuentaBancaria'));
    }

    public function store(Request $request, ServicioMovimientos $servicio): JsonResponse
    {
        $datos = $request->validate([
            'cuenta' => ['required', 'uuid'],
            'fecha_operacion' => ['nullable', 'date_format:Y-m-d'],
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
            'cargo' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'abono' => ['nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'concepto' => ['required', 'string', 'max:500'],
        ]);
        $monto = Decimal::de($datos['cargo'] ?? null)->plus(Decimal::de($datos['abono'] ?? null));
        $usuario = $this->autorizar($request, Permisos::MOVIMIENTO_REGISTRAR, null, $monto);
        $cuenta = CuentaBancaria::query()->where('uuid', $datos['cuenta'])->firstOrFail();

        return $this->idempotente($request, 'tesoreria.movimiento.registrar', $datos, function () use ($servicio, $cuenta, $datos, $usuario, $request) {
            $m = $servicio->registrar($cuenta, $datos, $usuario->id);
            $request->attributes->set('tesoreria.estados', $servicio->estados([$m->id]));

            return [['data' => (new MovimientoRecurso($m->load('cuentaBancaria')))->toArray($request)], $m];
        });
    }

    public function reversar(Request $request, MovimientoBancario $movimiento, ServicioMovimientos $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::MOVIMIENTO_REVERSAR, null, $movimiento->monto());
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return $this->idempotente($request, 'tesoreria.movimiento.reversar', $datos + ['movimiento' => $movimiento->uuid], function () use ($servicio, $movimiento, $datos, $usuario, $request) {
            $m = $servicio->reversar($movimiento, $datos['motivo'], $usuario->id);
            $request->attributes->set('tesoreria.estados', $servicio->estados([$m->id]));

            return [['data' => (new MovimientoRecurso($m->load('cuentaBancaria')))->toArray($request)], $m];
        });
    }
}
