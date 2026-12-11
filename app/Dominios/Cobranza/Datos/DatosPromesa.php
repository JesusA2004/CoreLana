<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Datos;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Datos de una promesa de pago. El monto llega como cadena decimal (nunca float).
 */
final readonly class DatosPromesa
{
    public BigDecimal $monto;

    public function __construct(
        string $monto,
        public string $fechaCompromiso,
        public ?int $cuotaId = null,
        public ?string $comentario = null,
    ) {
        try {
            $this->monto = Decimal::desdeEntrada($monto)->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException('El monto admite como máximo 2 decimales.');
        } catch (MathException) {
            throw new InvalidArgumentException('El monto no es una cadena decimal válida.');
        }
        if (! $this->monto->isPositive()) {
            throw new InvalidArgumentException('El monto de la promesa debe ser mayor que cero.');
        }
    }
}
