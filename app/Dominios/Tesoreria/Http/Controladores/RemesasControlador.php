<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Dominios\Tesoreria\Http\Recursos\TrasladoRecurso;
use App\Dominios\Tesoreria\Servicios\ServicioTraslados;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RemesasControlador extends TrasladosControlador
{
    protected function tipo(): TipoTraslado
    {
        return TipoTraslado::Remesa;
    }

    public function store(Request $request, ServicioTraslados $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $datos = $request->validate([
            'origen_tipo' => ['required', 'in:sucursal,caja'],
            'sucursal' => ['required', 'uuid'],
            'caja_uuid' => ['nullable', 'uuid'],
            'cuenta_destino' => ['required', 'uuid'],
            'monto' => ['required', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'medio' => ['required', 'in:transferencia,efectivo,cheque,deposito'],
            'concepto' => ['nullable', 'string', 'max:300'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'evidencia' => ['nullable', 'array'],
            'evidencia.folio' => ['nullable', 'string', 'max:100'],
            'evidencia.archivo_hash' => ['nullable', 'string', 'size:64'],
            'evidencia.archivo_ruta' => ['nullable', 'string', 'max:500'],
            'evidencia.descripcion' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->idempotente($request, 'tesoreria.remesa.solicitar', $datos, function () use ($servicio, $datos, $usuario, $request) {
            $r = $servicio->registrarRemesa($datos, $usuario);

            return [['data' => (new TrasladoRecurso($r))->toArray($request)], $r];
        });
    }
}
