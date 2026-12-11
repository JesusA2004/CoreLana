<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Dominios\Tesoreria\Http\Recursos\TrasladoRecurso;
use App\Dominios\Tesoreria\Servicios\ServicioTraslados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FondeosControlador extends TrasladosControlador
{
    protected function tipo(): TipoTraslado
    {
        return TipoTraslado::Fondeo;
    }

    public function store(Request $request, ServicioTraslados $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $datos = $request->validate([
            'cuenta_origen' => ['required', 'uuid'],
            'destino_tipo' => ['required', 'in:sucursal,caja,cuenta_bancaria'],
            'sucursal' => ['nullable', 'uuid'],
            'caja_uuid' => ['nullable', 'uuid'],
            'cuenta_destino' => ['nullable', 'uuid'],
            'monto' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'medio' => ['required', 'in:transferencia,efectivo,cheque,deposito'],
            'concepto' => ['nullable', 'string', 'max:300'],
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return $this->idempotente($request, 'tesoreria.fondeo.solicitar', $datos, function () use ($servicio, $datos, $usuario, $request) {
            $f = $servicio->solicitarFondeo($datos, $usuario);

            return [['data' => (new TrasladoRecurso($f))->toArray($request)], $f];
        });
    }
}
