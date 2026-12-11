<?php

namespace App\Dominios\Tesoreria\Datos;

use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Operación interna conciliable. sentido = efecto esperado en la cuenta bancaria
 * (abono: entra dinero, p. ej. un pago por transferencia; cargo: sale, p. ej. un desembolso).
 */
final readonly class OperacionConciliable
{
    public function __construct(
        public string $tipo,
        public ?int $id,
        public string $uuid,
        public int $cuentaBancariaId,
        public SentidoMovimiento $sentido,
        public BigDecimal $monto,
        public CarbonImmutable $fecha,
        public ?string $referencia = null,
        public ?string $descripcion = null,
    ) {}

    public function clave(): string
    {
        return $this->tipo.'|'.strtolower($this->uuid);
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'tipo' => $this->tipo,
            'uuid' => $this->uuid,
            'sentido' => $this->sentido->value,
            'monto' => (string) $this->monto->toScale(2),
            'fecha' => $this->fecha->toDateString(),
            'referencia' => $this->referencia,
            'descripcion' => $this->descripcion,
        ];
    }
}
