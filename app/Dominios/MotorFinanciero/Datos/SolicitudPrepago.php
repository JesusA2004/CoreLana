<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Abono anticipado a capital sobre una tabla vigente.
 *
 * $ultimaCuotaPagada: número de la última cuota totalmente liquidada (0 si ninguna).
 * $fechaAbono: debe caer en el periodo de la cuota siguiente: inicio ≤ fecha < vencimiento.
 * $saldoCapital: saldo insoluto antes del abono; null = saldo inicial de la cuota siguiente.
 */
final readonly class SolicitudPrepago
{
    public DateTimeImmutable $fechaAbono;

    public BigDecimal $abonoCapital;

    public ?BigDecimal $saldoCapital;

    public function __construct(
        public ParametrosTabla $parametros,
        public TablaAmortizacion $tabla,
        public int $ultimaCuotaPagada,
        DateTimeImmutable|string $fechaAbono,
        BigDecimal|string|int $abonoCapital,
        public TipoRecalculoPrepago $tipo,
        BigDecimal|string|int|null $saldoCapital = null,
    ) {
        $this->fechaAbono = Fechas::de($fechaAbono);
        $this->abonoCapital = Montos::dinero($abonoCapital, 'abono a capital');
        $this->saldoCapital = $saldoCapital === null ? null : Montos::dinero($saldoCapital, 'saldo de capital');
    }
}
