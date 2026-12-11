<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use Brick\Math\BigDecimal;

/**
 * Exposición de cartera de una persona (la provee Créditos mediante FuenteCarteraRiesgo).
 */
final readonly class ExposicionPersona
{
    public function __construct(
        public int $personaId,
        public int $creditosActivos,
        public BigDecimal $saldoTotal,
        public int $diasAtrasoActual,
        public int $diasAtrasoHace30Dias,
    ) {}
}
