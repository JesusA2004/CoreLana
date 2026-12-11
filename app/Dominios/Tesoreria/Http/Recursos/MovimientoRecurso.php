<?php

namespace App\Dominios\Tesoreria\Http\Recursos;

use App\Dominios\Tesoreria\Enums\EstadoConciliacionMovimiento;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * estado_conciliacion lo calcula el controlador (atributo de solicitud tesoreria.estados).
 *
 * @mixin MovimientoBancario
 */
final class MovimientoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<int, EstadoConciliacionMovimiento> $estados */
        $estados = $request->attributes->get('tesoreria.estados', []);

        return [
            'uuid' => $this->uuid,
            'cuenta_bancaria_uuid' => $this->relationLoaded('cuentaBancaria') ? $this->cuentaBancaria->uuid : null,
            'fecha_operacion' => $this->fecha_operacion->toDateString(),
            'fecha_valor' => $this->fecha_valor->toDateString(),
            'registrado_en' => $this->registrado_en->toIso8601String(),
            'cargo' => (string) $this->cargo,
            'abono' => (string) $this->abono,
            'saldo_reportado' => $this->saldo_reportado !== null ? (string) $this->saldo_reportado : null,
            'referencia' => $this->referencia,
            'concepto' => $this->concepto,
            'origen' => $this->origen->value,
            'numero_linea' => $this->numero_linea,
            'es_reverso' => $this->movimiento_revertido_id !== null,
            'estado_conciliacion' => isset($estados[$this->id]) ? $estados[$this->id]->value : null,
        ];
    }
}
