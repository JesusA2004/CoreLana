<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use Carbon\CarbonImmutable;

/**
 * Cuota PENDIENTE de un crédito migrado (calendario remanente al corte): número y fechas originales del
 * sistema anterior y el saldo pendiente por categoría (CategoriaConcepto => monto decimal en cadena).
 * Las cuotas ya pagadas en el sistema anterior no se migran.
 */
final readonly class DatosCuotaMigrada
{
    /**
     * @param  array<string, string>  $conceptos  categoría => saldo pendiente al corte (≥ 0, 2 decimales)
     */
    public function __construct(
        public int $numero,
        public CarbonImmutable $fechaInicio,
        public CarbonImmutable $fechaVencimiento,
        public array $conceptos,
    ) {}
}
