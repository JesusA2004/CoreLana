<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\Gasto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Gasto
 */
final class GastoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Gasto $g */
        $g = $this->resource;

        return [
            'uuid' => $g->uuid,
            'folio' => $g->folio,
            'estado' => $g->estado->value,
            'sucursal' => $g->relationLoaded('sucursal') && $g->sucursal !== null ? ['uuid' => $g->sucursal->uuid, 'nombre' => $g->sucursal->nombre] : null,
            'categoria' => $g->relationLoaded('categoria') ? ['uuid' => $g->categoria->uuid, 'clave' => $g->categoria->clave, 'nombre' => $g->categoria->nombre] : null,
            'clasificacion' => $g->relationLoaded('clasificacion') ? ['uuid' => $g->clasificacion->uuid, 'clave' => $g->clasificacion->clave, 'tipo_kpi' => $g->clasificacion->tipo_kpi->value] : null,
            'proveedor' => $g->relationLoaded('proveedor') && $g->proveedor !== null ? ['uuid' => $g->proveedor->uuid, 'nombre' => $g->proveedor->nombre, 'rfc' => $g->proveedor->rfc_mascara] : null,
            'solicitante' => $g->relationLoaded('solicitante') ? ['uuid' => $g->solicitante->uuid, 'nombre' => $g->solicitante->name] : null,
            'autorizado_por' => $g->relationLoaded('autorizador') && $g->autorizador !== null ? ['uuid' => $g->autorizador->uuid, 'nombre' => $g->autorizador->name] : null,
            'concepto' => $g->concepto,
            'observacion' => $g->observacion,
            'justificacion' => $g->justificacion,
            'subtotal' => (string) $g->subtotal,
            'iva' => (string) $g->iva,
            'total' => (string) $g->total,
            'monto_empleado' => (string) $g->monto_empleado,
            'monto_empresa' => (string) $g->monto_empresa,
            'moneda' => $g->moneda,
            'fecha_gasto' => $g->fecha_gasto->toDateString(),
            'registrado_en' => $g->registrado_en->toIso8601String(),
            'medio_pago' => $g->medio_pago->value,
            'cuenta_bancaria' => $g->relationLoaded('cuentaBancaria') && $g->cuentaBancaria !== null ? ['uuid' => $g->cuentaBancaria->uuid, 'alias' => $g->cuentaBancaria->alias] : null,
            'referencia_pago' => $g->referencia_pago,
            'aprobaciones_requeridas' => $g->aprobaciones_requeridas,
            'solicitado_en' => $g->solicitado_en?->toIso8601String(),
            'autorizado_en' => $g->autorizado_en?->toIso8601String(),
            'pagado_en' => $g->pagado_en?->toIso8601String(),
            'fecha_pago' => $g->fecha_pago?->toDateString(),
            'comprobado_en' => $g->comprobado_en?->toIso8601String(),
            'cerrado_en' => $g->cerrado_en?->toIso8601String(),
            'motivo_cierre' => $g->motivo_cierre,
            'periodo_recurrente' => $g->periodo_recurrente,
            'alcance_atribucion' => $g->alcance_atribucion->value,
            'atribuido_a' => [
                'colaborador' => $g->relationLoaded('atribuidoUsuario') && $g->atribuidoUsuario !== null ? ['uuid' => $g->atribuidoUsuario->uuid, 'nombre' => $g->atribuidoUsuario->name] : null,
                'ruta' => $g->relationLoaded('atribuidoRuta') && $g->atribuidoRuta !== null ? ['uuid' => $g->atribuidoRuta->uuid, 'clave' => $g->atribuidoRuta->clave, 'nombre' => $g->atribuidoRuta->nombre] : null,
            ],
            'prorrateado' => $g->prorrateado,
            'prorrateo' => $g->relationLoaded('prorrateos') ? ProrrateoGastoRecurso::collection($g->prorrateos)->resolve($request) : null,
        ];
    }
}
