<?php

namespace App\Dominios\Tesoreria\Datos;

use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Flujo programado: abono = entrada de efectivo, cargo = salida. */
final readonly class FlujoProyectado
{
    public function __construct(
        public CarbonImmutable $fecha,
        public SentidoMovimiento $sentido,
        public BigDecimal $monto,
        public string $concepto,
        public string $origen,
        public ?string $referenciaUuid = null,
    ) {}
}
