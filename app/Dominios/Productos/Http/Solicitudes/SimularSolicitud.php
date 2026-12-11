<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Permisos;
use App\Nucleo\Dinero\Decimal;
use DateTimeImmutable;
use Illuminate\Validation\Rule;

final class SimularSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return Permisos::SIMULACION_SIMULAR;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'monto' => ['required', DecimalCadena::monto()],
            'plazo' => ['required', 'integer:strict', 'min:1', 'max:10000'],
            'frecuencia' => ['required', Rule::enum(Frecuencia::class)],
            'fecha_desembolso' => ['sometimes', 'date_format:Y-m-d'],
            'fecha_primer_pago' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'periodos_gracia' => ['sometimes', 'integer:strict', 'min:0', 'max:120'],
            'cliente' => ['sometimes', 'array'],
            'cliente.ciclo' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'cliente.segmento' => ['sometimes', 'nullable', 'string', 'max:60'],
            'cliente.edad' => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:130'],
            'cliente.antiguedad_meses' => ['sometimes', 'nullable', 'integer:strict', 'min:0'],
            'cliente.ingreso_mensual' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function aDatos(): SolicitudSimulacion
    {
        $v = $this->validated();
        $cliente = $v['cliente'] ?? [];

        return new SolicitudSimulacion(
            monto: Decimal::de($v['monto']),
            plazo: $v['plazo'],
            frecuencia: Frecuencia::from($v['frecuencia']),
            fechaDesembolso: new DateTimeImmutable($v['fecha_desembolso'] ?? now()->format('Y-m-d')),
            fechaPrimerPago: isset($v['fecha_primer_pago']) ? new DateTimeImmutable($v['fecha_primer_pago']) : null,
            periodosGracia: $v['periodos_gracia'] ?? 0,
            ciclo: $cliente['ciclo'] ?? null,
            segmento: $cliente['segmento'] ?? null,
            sucursalUuid: $v['sucursal'] ?? null,
            edad: $cliente['edad'] ?? null,
            antiguedadMeses: $cliente['antiguedad_meses'] ?? null,
            ingresoMensual: isset($cliente['ingreso_mensual']) ? Decimal::de($cliente['ingreso_mensual']) : null,
        );
    }
}
