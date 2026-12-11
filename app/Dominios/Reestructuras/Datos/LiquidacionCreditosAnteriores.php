<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Datos;

/**
 * CONTRATO con Desembolsos: créditos que el desembolso del crédito nuevo debe liquidar con el
 * descuento `liquidacion_credito` (clase DESCUENTO), cotizados por Créditos::cotizarLiquidacion a la
 * fecha indicada. Montos como cadena decimal (escala 2).
 *
 *   $l = app(ConsultaLiquidacionesRenovacion::class)->paraCreditoNuevo($creditoNuevoUuid, $fechaDesembolso);
 *   foreach ($l?->creditos ?? [] as $c) { // $c->creditoUuid, $c->montoCotizado ... }
 */
final readonly class LiquidacionCreditosAnteriores
{
    /**
     * @param  list<CreditoALiquidar>  $creditos
     */
    public function __construct(
        public string $solicitudReestructuraUuid,
        public string $tipo,
        public ?string $creditoNuevoUuid,
        public string $fecha,
        public array $creditos,
        public string $total,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'solicitud_reestructura_uuid' => $this->solicitudReestructuraUuid,
            'tipo' => $this->tipo,
            'credito_nuevo_uuid' => $this->creditoNuevoUuid,
            'fecha' => $this->fecha,
            'total' => $this->total,
            'creditos' => array_map(fn (CreditoALiquidar $c) => $c->aArreglo(), $this->creditos),
        ];
    }
}
