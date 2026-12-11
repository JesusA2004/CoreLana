<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

/**
 * Resultado de aplicarPago / condonar / reversarAplicacion. Montos como cadena decimal.
 * Invariante (pagos): aplicado + excedente = monto.
 */
final readonly class ResultadoAplicacion
{
    /**
     * @param  list<AplicacionDetalle>  $aplicaciones
     * @param  array<string, string>  $importesContables  concepto contable => importe (pago.aplicado)
     * @param  list<string>  $observaciones  credito_liquidado, credito_reestructurado, credito_cancelado,
     *                                       credito_pendiente_desembolso, recuperacion_cartera_castigada,
     *                                       excedente_a_saldo_a_favor, fecha_valor_anterior_al_desembolso,
     *                                       abono_capital_no_aplicable_se_aplica_adelantado
     */
    public function __construct(
        public string $movimientoUuid,
        public string $creditoUuid,
        public string $numeroContrato,
        public string $monto,
        public string $aplicado,
        public string $excedente,
        public string $saldoAFavor,
        public string $estadoCredito,
        public bool $liquidado,
        public int $diasAtrasoContrato,
        public array $aplicaciones,
        public array $importesContables,
        public ?string $polizaUuid = null,
        public bool $repetida = false,
        public ?string $versionCondicionesUuid = null,
        public array $observaciones = [],
    ) {}

    /** aplicada | aplicada_con_observacion (ADR 0006). */
    public function estado(): string
    {
        return $this->observaciones === [] ? 'aplicada' : 'aplicada_con_observacion';
    }

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'movimiento_uuid' => $this->movimientoUuid,
            'credito_uuid' => $this->creditoUuid,
            'numero_contrato' => $this->numeroContrato,
            'monto' => $this->monto,
            'aplicado' => $this->aplicado,
            'excedente' => $this->excedente,
            'saldo_a_favor' => $this->saldoAFavor,
            'estado_credito' => $this->estadoCredito,
            'liquidado' => $this->liquidado,
            'dias_atraso_contrato' => $this->diasAtrasoContrato,
            'version_condiciones_uuid' => $this->versionCondicionesUuid,
            'aplicaciones' => array_map(fn (AplicacionDetalle $a) => $a->aArreglo(), $this->aplicaciones),
            'importes_contables' => $this->importesContables,
            'repetida' => $this->repetida,
            'estado' => $this->estado(),
            'observaciones' => $this->observaciones,
        ];
    }
}
