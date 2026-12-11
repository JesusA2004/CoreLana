<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Servicios\Fechas;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Datos de la solicitud contra los que se evalúan las reglas de tasa.
 */
final readonly class ContextoTasa
{
    public BigDecimal $monto;

    public DateTimeImmutable $fecha;

    public function __construct(
        BigDecimal|string|int $monto,
        public int $plazo,
        public Frecuencia $frecuencia,
        DateTimeImmutable|string $fecha,
        public ?int $ciclo = null,
        public ?string $segmento = null,
        public int|string|null $sucursal = null,
    ) {
        $this->monto = Montos::dinero($monto, 'monto');
        $this->fecha = Fechas::de($fecha);
    }
}
