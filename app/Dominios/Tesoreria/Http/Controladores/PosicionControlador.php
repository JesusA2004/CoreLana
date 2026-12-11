<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ProyeccionFlujoEfectivo;
use App\Dominios\Tesoreria\Servicios\RelojTesoreria;
use App\Dominios\Tesoreria\Servicios\ServicioPosicionEfectivo;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PosicionControlador extends ControladorTesoreria
{
    public function posicion(Request $request, ServicioPosicionEfectivo $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::POSICION_VER);
        $f = $request->validate(['al' => ['nullable', 'date_format:Y-m-d']]);
        $al = isset($f['al']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $f['al']) ?: null) : null;

        return response()->json(['data' => $servicio->posicion($al) + ['en_transito' => $servicio->enTransito()]]);
    }

    public function flujo(Request $request, ProyeccionFlujoEfectivo $proyeccion, RelojTesoreria $reloj): JsonResponse
    {
        $this->autorizar($request, Permisos::FLUJO_VER);
        $f = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);
        $desde = isset($f['desde']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $f['desde']) ?: $reloj->hoy()) : $reloj->hoy();
        $hasta = isset($f['hasta']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $f['hasta']) ?: $desde->addDays(30)) : $desde->addDays(30);
        if ($desde->diffInDays($hasta) > 366) {
            abort(422, 'El horizonte máximo de proyección es de 366 días.');
        }

        return response()->json(['data' => $proyeccion->proyectar($desde, $hasta, $f['moneda'] ?? 'MXN')]);
    }
}
