<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrasladoTesoreria */
final class TrasladoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cuenta = fn (?int $id) => PrecargaUuids::uuid('cuentas_bancarias', $id, fn () => CuentaBancaria::query()->whereKey($id)->value('uuid'));
        $sucursal = fn (?int $id) => PrecargaUuids::uuid('sucursales', $id, fn () => Sucursal::query()->whereKey($id)->value('uuid'));
        /** @var TrasladoTesoreria $t */
        $t = $this->resource;

        $datos = [
            'tipo' => $t->tipoTraslado()->value,
            'uuid' => $t->uuid,
            'folio' => $t->folio,
            'estado' => $t->estado->value,
            'monto' => (string) $t->monto,
            'moneda' => $t->moneda,
            'medio' => $t->medio->value,
            'requiere_dual' => $t->requiere_dual,
            'autorizaciones' => ($t->primer_autorizador_id !== null ? 1 : 0) + ($t->autorizado_por !== null ? 1 : 0),
            'concepto' => $t->concepto,
            'referencia' => $t->referencia,
            'fecha_valor' => $t->fecha_valor?->toDateString(),
            'evidencia' => $t->evidencia,
            'motivo' => $t->motivo,
            'autorizado_en' => $t->autorizado_en?->toIso8601String(),
            'enviado_en' => $t->enviado_en?->toIso8601String(),
            'recibido_en' => $t->recibido_en?->toIso8601String(),
            'finalizado_en' => $t->finalizado_en?->toIso8601String(),
            'creado_en' => $t->created_at?->toIso8601String(),
        ];

        if ($t instanceof Fondeo) {
            return $datos + [
                'cuenta_origen_uuid' => $cuenta($t->cuenta_bancaria_origen_id),
                'destino_tipo' => $t->destino_tipo->value,
                'destino_sucursal_uuid' => $sucursal($t->destino_sucursal_id),
                'destino_caja_uuid' => $t->destino_caja_uuid,
                'destino_cuenta_uuid' => $cuenta($t->destino_cuenta_bancaria_id),
            ];
        }

        /** @var Remesa $t */
        return $datos + [
            'origen_tipo' => $t->origen_tipo->value,
            'origen_sucursal_uuid' => $sucursal($t->origen_sucursal_id),
            'origen_caja_uuid' => $t->origen_caja_uuid,
            'destino_cuenta_uuid' => $cuenta($t->destino_cuenta_bancaria_id),
        ];
    }
}
