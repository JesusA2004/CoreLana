<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Consultas\ConsultaTiemposSolicitud;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MetricasControlador extends ControladorOriginacion
{
    public function tiemposPorEstado(Request $request, ConsultaTiemposSolicitud $consulta): JsonResponse
    {
        $this->autorizar($request, Permisos::METRICAS_VER);
        $v = $request->validate([
            'desde' => ['sometimes', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'date_format:Y-m-d'],
            'sucursal' => ['sometimes', 'uuid'],
            'producto' => ['sometimes', 'uuid'],
        ]);

        return response()->json(['data' => $consulta->porEstado([
            'desde' => $v['desde'] ?? null,
            'hasta' => $v['hasta'] ?? null,
            'sucursal_id' => $this->id(Sucursal::class, $v['sucursal'] ?? null, 'sucursal'),
            'producto_crediticio_id' => $this->id(ProductoCrediticio::class, $v['producto'] ?? null, 'producto'),
        ], (string) config('originacion.conexion_metricas', 'reportes'))]);
    }
}
