<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Http\Recursos\EstadoCuentaRecurso;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ImportadorEstadoCuenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;

final class EstadosCuentaControlador extends ControladorTesoreria
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::ESTADO_CUENTA_VER);
        $filtros = $request->validate(['cuenta' => ['nullable', 'uuid'], 'por_pagina' => ['nullable', 'integer', 'between:1,200']]);

        $estados = EstadoCuentaBancario::query()->with('cuentaBancaria')
            ->when($filtros['cuenta'] ?? null, fn ($q, $v) => $q->whereHas('cuentaBancaria', fn ($c) => $c->where('uuid', $v)))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($filtros['por_pagina'] ?? 50));

        return EstadoCuentaRecurso::collection($estados);
    }

    public function show(Request $request, EstadoCuentaBancario $estadoCuenta): EstadoCuentaRecurso
    {
        $this->autorizar($request, Permisos::ESTADO_CUENTA_VER);

        return new EstadoCuentaRecurso($estadoCuenta->load('cuentaBancaria'));
    }

    /**
     * Carga multipart: archivo (csv/xlsx), cuenta (uuid), layout (uuid), saldo_inicial/saldo_final
     * opcionales (cadenas). Idempotente por Idempotency-Key y además por hash del archivo.
     */
    public function importar(Request $request, ImportadorEstadoCuenta $importador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::ESTADO_CUENTA_IMPORTAR);
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'max:20480', 'extensions:csv,txt,xlsx'],
            'cuenta' => ['required', 'uuid'],
            'layout' => ['required', 'uuid'],
            'saldo_inicial' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
            'saldo_final' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
        ]);
        /** @var UploadedFile $archivo */
        $archivo = $datos['archivo'];
        $cuenta = CuentaBancaria::query()->where('uuid', $datos['cuenta'])->firstOrFail();
        $layout = LayoutEstadoCuenta::query()->where('uuid', $datos['layout'])->firstOrFail();
        $ruta = (string) $archivo->getRealPath();

        return $this->idempotente($request, 'tesoreria.estado_cuenta.importar', [
            'cuenta' => $datos['cuenta'], 'layout' => $datos['layout'], 'archivo' => hash_file('sha256', $ruta),
            'saldo_inicial' => $datos['saldo_inicial'] ?? null, 'saldo_final' => $datos['saldo_final'] ?? null,
        ], function () use ($importador, $cuenta, $layout, $ruta, $archivo, $datos, $usuario, $request) {
            $resultado = $importador->importar($cuenta, $layout, $ruta, $archivo->getClientOriginalName(), $datos['saldo_inicial'] ?? null, $datos['saldo_final'] ?? null, $usuario->id);
            $estado = $resultado['estado_cuenta']->load('cuentaBancaria');

            return [['data' => (new EstadoCuentaRecurso($estado))->toArray($request), 'repetido' => $resultado['repetido']], $estado];
        });
    }
}
