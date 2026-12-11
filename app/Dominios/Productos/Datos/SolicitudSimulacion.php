<?php

namespace App\Dominios\Productos\Datos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Entrada de una simulación contra la versión vigente de un producto. Los datos del
 * cliente son opcionales: la elegibilidad se valida con los datos proporcionados.
 */
final readonly class SolicitudSimulacion
{
    public function __construct(
        public BigDecimal $monto,
        public int $plazo,
        public Frecuencia $frecuencia,
        public DateTimeImmutable $fechaDesembolso,
        public ?DateTimeImmutable $fechaPrimerPago = null,
        public int $periodosGracia = 0,
        public ?int $ciclo = null,
        public ?string $segmento = null,
        public ?string $sucursalUuid = null,
        public ?int $edad = null,
        public ?int $antiguedadMeses = null,
        public ?BigDecimal $ingresoMensual = null,
    ) {}
}
