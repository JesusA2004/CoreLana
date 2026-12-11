<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ReferenciasPagoControlador extends ControladorTesoreria
{
    /** Valida formato + dígitos verificadores y, con permiso de consulta, indica si está registrada. */
    public function validar(Request $request, GeneradorReferenciaPago $generador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::REFERENCIA_VALIDAR);
        $datos = $request->validate(['referencia' => ['required', 'string', 'max:40']]);
        $analisis = $generador->analizar($datos['referencia']);

        if (! $this->autorizador->puede($usuario, Permisos::REFERENCIA_VER, AmbitoOperacion::empresa($this->contexto->idRequerido()))) {
            $analisis = ['referencia' => $analisis['referencia'], 'valida' => $analisis['valida']];
        }

        return response()->json(['data' => $analisis]);
    }
}
