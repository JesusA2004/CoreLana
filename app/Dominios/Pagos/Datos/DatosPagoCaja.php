<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Pago en ventanilla (cajero de sucursal): entra a la sesión de caja del operador (o a la de
 * continuidad si su caja no está abierta, ADR 0006). fechaValor por omisión: hoy en la zona de la empresa.
 */
final readonly class DatosPagoCaja
{
    public function __construct(
        public string $creditoUuid,
        public mixed $monto,
        public User $operador,
        public string $medioCodigo = 'efectivo',
        public CarbonImmutable|string|null $fechaValor = null,
        public ?string $cajaUuid = null,
        public ?string $referenciaExterna = null,
        public string $operacion = 'pago_contrato',
        public EstrategiaExcedente $estrategiaExcedente = EstrategiaExcedente::PagoAdelantado,
    ) {}

    public function solicitud(CarbonImmutable $hoy): SolicitudPago
    {
        return new SolicitudPago(
            canal: CanalPago::CajaSucursal,
            monto: $this->monto,
            fechaValor: $this->fechaValor ?? $hoy,
            medioCodigo: $this->medioCodigo,
            operador: $this->operador,
            creditoUuid: $this->creditoUuid,
            cajaUuid: $this->cajaUuid,
            referenciaExterna: $this->referenciaExterna,
            operacion: $this->operacion,
            estrategiaExcedente: $this->estrategiaExcedente,
        );
    }
}
