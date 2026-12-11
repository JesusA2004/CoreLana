<?php

namespace App\Dominios\Tesoreria\Datos;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Línea de estado de cuenta ya interpretada según el layout. */
final readonly class LineaEstadoCuenta
{
    public function __construct(
        public int $numeroLinea,
        public CarbonImmutable $fechaOperacion,
        public CarbonImmutable $fechaValor,
        public string $concepto,
        public ?string $referencia,
        public BigDecimal $cargo,
        public BigDecimal $abono,
        public ?BigDecimal $saldo,
    ) {}

    /** Contenido canónico (sin número de línea) para el hash de deduplicación. */
    public function contenido(): string
    {
        return implode('|', [
            $this->fechaOperacion->toDateString(),
            $this->fechaValor->toDateString(),
            (string) $this->cargo,
            (string) $this->abono,
            $this->saldo !== null ? (string) $this->saldo : '',
            strtoupper((string) preg_replace('/\s+/', ' ', trim((string) $this->referencia))),
            strtoupper((string) preg_replace('/\s+/', ' ', trim($this->concepto))),
        ]);
    }
}
