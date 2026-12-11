<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Recursos;

use App\Dominios\Gastos\Modelos\PlantillaGastoRecurrente;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PlantillaGastoRecurrente
 */
final class PlantillaRecurrenteRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PlantillaGastoRecurrente $p */
        $p = $this->resource;

        return [
            'uuid' => $p->uuid,
            'nombre' => $p->nombre,
            'concepto' => $p->concepto,
            'subtotal' => (string) $p->subtotal,
            'iva' => (string) $p->iva,
            'total' => (string) $p->total,
            'moneda' => $p->moneda,
            'medio_pago' => $p->medio_pago->value,
            'periodicidad' => $p->periodicidad->value,
            'dia' => $p->dia,
            'vigente_desde' => $p->vigente_desde->toDateString(),
            'vigente_hasta' => $p->vigente_hasta?->toDateString(),
            'ultimo_periodo_generado' => $p->ultimo_periodo_generado,
            'activa' => $p->activa,
            'alcance_atribucion' => $p->alcance_atribucion?->value,
        ];
    }
}
