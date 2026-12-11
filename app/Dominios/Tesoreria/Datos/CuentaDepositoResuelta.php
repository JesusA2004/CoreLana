<?php

namespace App\Dominios\Tesoreria\Datos;

use App\Dominios\Tesoreria\Enums\AlcanceCuentaDeposito;
use Carbon\CarbonImmutable;

/**
 * Cuenta a la que un cliente debe depositar, resuelta EN VIVO (sin caché) desde la configuración.
 * Contiene los datos completos; aArreglo() decide si se enmascaran.
 */
final readonly class CuentaDepositoResuelta
{
    public function __construct(
        public string $configuracionUuid,
        public AlcanceCuentaDeposito $alcance,
        public CarbonImmutable $vigenteDesde,
        public ?CarbonImmutable $vigenteHasta,
        public string $cuentaBancariaUuid,
        public string $bancoNombre,
        public string $bancoClave,
        public ?string $codigoSpei,
        public string $beneficiario,
        public ?string $clabe,
        public ?string $clabeEnmascarada,
        public string $numeroCuenta,
        public string $numeroCuentaEnmascarado,
        public string $moneda,
        public ?string $convenio,
        public ?string $instrucciones,
        public ?string $referenciaPago = null,
    ) {}

    public function conReferencia(?string $referencia): self
    {
        return new self(
            $this->configuracionUuid, $this->alcance, $this->vigenteDesde, $this->vigenteHasta, $this->cuentaBancariaUuid,
            $this->bancoNombre, $this->bancoClave, $this->codigoSpei, $this->beneficiario, $this->clabe, $this->clabeEnmascarada,
            $this->numeroCuenta, $this->numeroCuentaEnmascarado, $this->moneda, $this->convenio, $this->instrucciones, $referencia,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(bool $completa): array
    {
        return [
            'configuracion_uuid' => $this->configuracionUuid,
            'alcance' => $this->alcance->value,
            'vigente_desde' => $this->vigenteDesde->toIso8601String(),
            'vigente_hasta' => $this->vigenteHasta?->toIso8601String(),
            'cuenta_bancaria_uuid' => $this->cuentaBancariaUuid,
            'banco' => ['nombre' => $this->bancoNombre, 'clave' => $this->bancoClave, 'codigo_spei' => $this->codigoSpei],
            'beneficiario' => $this->beneficiario,
            'clabe' => $completa ? $this->clabe : $this->clabeEnmascarada,
            'numero_cuenta' => $completa ? $this->numeroCuenta : $this->numeroCuentaEnmascarado,
            'datos_completos' => $completa,
            'moneda' => $this->moneda,
            'convenio' => $this->convenio,
            'instrucciones' => $this->instrucciones,
            'referencia_pago' => $this->referenciaPago,
        ];
    }
}
