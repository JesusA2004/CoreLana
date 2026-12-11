<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Datos;

use App\Nucleo\Dinero\Decimal;

/**
 * Cobro esperado en el día para un crédito de la cartera del gestor (sección "cobros_hoy").
 * Montos como cadenas decimales; dato de corte (no autoridad de cálculo).
 */
final readonly class CobroDelDiaDispositivo
{
    public string $montoExigible;

    public string $montoAtrasado;

    public string $total;

    public function __construct(
        public string $creditoUuid,
        public int $numeroCuota,
        public string $fechaVencimiento,
        string $montoExigible,
        string $montoAtrasado,
        public string $datoCorteEn,
        public ?string $cuotaUuid = null,
    ) {
        $this->montoExigible = Decimal::texto($montoExigible);
        $this->montoAtrasado = Decimal::texto($montoAtrasado);
        $this->total = Decimal::texto(Decimal::de($montoExigible)->plus(Decimal::de($montoAtrasado)));
    }

    public function clave(): string
    {
        return 'cobro:'.$this->creditoUuid.':'.$this->numeroCuota;
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'credito_uuid' => $this->creditoUuid,
            'cuota_uuid' => $this->cuotaUuid,
            'numero_cuota' => $this->numeroCuota,
            'fecha_vencimiento' => $this->fechaVencimiento,
            'monto_exigible' => $this->montoExigible,
            'monto_atrasado' => $this->montoAtrasado,
            'total' => $this->total,
            'dato_corte_en' => $this->datoCorteEn,
        ];
    }
}
