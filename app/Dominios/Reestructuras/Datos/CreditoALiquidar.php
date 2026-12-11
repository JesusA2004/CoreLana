<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Datos;

/**
 * Un crédito anterior a liquidar con su cotización (desglose de Créditos::cotizarLiquidacion).
 */
final readonly class CreditoALiquidar
{
    /**
     * @param  array<string, mixed>  $desglose
     */
    public function __construct(
        public string $creditoUuid,
        public string $numeroContrato,
        public string $montoCotizado,
        public string $tipoRelacion,
        public array $desglose,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'credito_uuid' => $this->creditoUuid,
            'numero_contrato' => $this->numeroContrato,
            'monto_cotizado' => $this->montoCotizado,
            'tipo_relacion' => $this->tipoRelacion,
            'desglose' => $this->desglose,
        ];
    }
}
