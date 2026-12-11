<?php

namespace App\Dominios\MotorFinanciero\Datos;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\Montos;
use Brick\Math\BigDecimal;

/**
 * Importe pendiente de un concepto de una cuota a una fecha. $codigo distingue conceptos
 * configurados del mismo tipo (p. ej. dos seguros); para capital/interés es el valor del tipo.
 */
final readonly class AdeudoConcepto
{
    public BigDecimal $monto;

    public string $codigo;

    public function __construct(
        public TipoConcepto $tipo,
        BigDecimal|string|int $monto,
        ?string $codigo = null,
    ) {
        $this->monto = Montos::dinero($monto, 'adeudo '.$tipo->value);
        $this->codigo = $codigo ?? $tipo->value;
        if ($this->monto->isNegative()) {
            throw new ExcepcionMotorFinanciero("Adeudo negativo en [{$this->codigo}].");
        }
    }
}
