<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Modelos\ConceptoCuota;
use Brick\Math\BigDecimal;

/**
 * Renglón a asentar en el libro. efecto: cargo (exigible), pago, condonacion, ajuste o
 * saldo_a_favor (sin concepto). monto con signo (los reversos lo niegan).
 */
final readonly class RenglonLibro
{
    public function __construct(
        public ?ConceptoCuota $concepto,
        public string $efecto,
        public BigDecimal $monto,
        public bool $esPagoAdelantado = false,
        public ?int $diasVencidoCuota = null,
        public ?CategoriaConcepto $categoria = null,
    ) {}

    public function negado(): self
    {
        return new self($this->concepto, $this->efecto, $this->monto->negated(), $this->esPagoAdelantado, $this->diasVencidoCuota, $this->categoria);
    }
}
