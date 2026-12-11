<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Orden de transferencia SPEI que se entrega al adaptador bancario. La CLABE del beneficiario viaja solo
 * aquí (nunca se registra en intentos ni bitácoras: ver resumen()).
 */
final readonly class OrdenDispersion
{
    public function __construct(
        public string $referenciaEnvio,
        public int $numeroIntento,
        public BigDecimal $monto,
        public string $clabeBeneficiario,
        public string $nombreBeneficiario,
        public string $concepto,
        public string $referenciaNumerica,
        public ?string $cuentaOrdenante,
        public CarbonImmutable $fecha,
        public string $moneda = 'MXN',
    ) {}

    /**
     * Resumen sin secretos para intentos_desembolso.solicitud_resumen.
     *
     * @return array<string, string|int>
     */
    public function resumen(): array
    {
        return [
            'referencia_envio' => $this->referenciaEnvio,
            'intento' => $this->numeroIntento,
            'monto' => (string) $this->monto,
            'moneda' => $this->moneda,
            'clabe_beneficiario' => str_repeat('*', 14).substr($this->clabeBeneficiario, -4),
            'banco_beneficiario' => substr($this->clabeBeneficiario, 0, 3),
            'concepto' => $this->concepto,
            'referencia_numerica' => $this->referenciaNumerica,
            'fecha' => $this->fecha->toDateString(),
        ];
    }
}
