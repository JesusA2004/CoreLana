<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Datos;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Datos de un crédito (o solicitud) para evaluar qué fuentes de fondeo lo admiten.
 * Lo construyen Originación/Créditos con ids internos de su propia empresa. `monto`: cadena decimal,
 * int o BigDecimal; un float se rechaza (InvalidArgumentException) aun sin strict_types en el llamador.
 */
final readonly class ContextoElegibilidad
{
    public BigDecimal $monto;

    public function __construct(
        public ?int $productoId,
        public ?int $sucursalId,
        mixed $monto,
        public ?int $plazoDias = null,
        public string $moneda = 'MXN',
        public ?string $fecha = null,
    ) {
        $this->monto = Decimal::monto(Decimal::desdeEntrada($monto));
        if (! $this->monto->isPositive()) {
            throw new InvalidArgumentException('El monto del crédito debe ser mayor que cero.');
        }
    }
}
