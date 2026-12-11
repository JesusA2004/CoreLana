<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

/**
 * Renglón del desglose de una aplicación (una fila de «Ingresos Cobranza»): cuota × concepto.
 * Montos como cadena decimal.
 */
final readonly class AplicacionDetalle
{
    public function __construct(
        public ?string $cuotaUuid,
        public ?int $numeroCuota,
        public ?string $fechaVencimientoCuota,
        public string $categoria,
        public ?string $tipoConcepto,
        public ?string $codigo,
        public string $monto,
        public bool $esPagoAdelantado,
        public ?int $diasVencidoCuota,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'cuota_uuid' => $this->cuotaUuid,
            'numero_cuota' => $this->numeroCuota,
            'fecha_vencimiento_cuota' => $this->fechaVencimientoCuota,
            'categoria' => $this->categoria,
            'tipo_concepto' => $this->tipoConcepto,
            'codigo' => $this->codigo,
            'monto' => $this->monto,
            'es_pago_adelantado' => $this->esPagoAdelantado,
            'dias_vencido_cuota' => $this->diasVencidoCuota,
        ];
    }
}
