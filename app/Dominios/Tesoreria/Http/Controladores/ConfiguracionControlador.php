<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Permisos;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ConfiguracionControlador extends ControladorTesoreria
{
    public function show(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::CONFIGURACION_VER);

        return response()->json(['data' => $this->datos(ConfiguracionTesoreria::actual())]);
    }

    public function update(Request $request, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::CONFIGURACION_EDITAR);
        $datos = $request->validate([
            'prefijo_referencia' => ['sometimes', 'nullable', 'string', 'regex:/^\d{0,6}$/'],
            'longitud_secuencia_referencia' => ['sometimes', 'integer', 'between:6,12'],
            'umbral_dual_fondeo' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'umbral_dual_remesa' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(\.\d{1,2})?$/'],
            'tolerancia_dias_conciliacion' => ['sometimes', 'integer', 'between:0,31'],
        ]);

        $config = DB::transaction(function () use ($datos, $auditoria) {
            $config = ConfiguracionTesoreria::query()->lockForUpdate()->first() ?? new ConfiguracionTesoreria;
            $antes = $config->exists ? $this->datos($config) : null;
            if (array_key_exists('prefijo_referencia', $datos)) {
                $datos['prefijo_referencia'] = (string) ($datos['prefijo_referencia'] ?? '');
                if ($config->exists && $datos['prefijo_referencia'] !== $config->prefijo_referencia && DB::table('referencias_pago')->where('empresa_id', $config->empresa_id)->exists()) {
                    abort(409, 'No se puede cambiar el prefijo de referencias cuando ya existen referencias emitidas.');
                }
            }
            $config->fill($datos);
            $config->save();
            $auditoria->registrar('tesoreria.configuracion.actualizada', $config, $antes, $this->datos($config));

            return $config;
        });

        return response()->json(['data' => $this->datos($config)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function datos(ConfiguracionTesoreria $c): array
    {
        return [
            'prefijo_referencia' => $c->prefijo_referencia,
            'longitud_secuencia_referencia' => $c->longitud_secuencia_referencia,
            'umbral_dual_fondeo' => $c->umbral_dual_fondeo !== null ? Decimal::texto($c->umbral_dual_fondeo) : null,
            'umbral_dual_remesa' => $c->umbral_dual_remesa !== null ? Decimal::texto($c->umbral_dual_remesa) : null,
            'tolerancia_dias_conciliacion' => $c->tolerancia_dias_conciliacion,
        ];
    }
}
