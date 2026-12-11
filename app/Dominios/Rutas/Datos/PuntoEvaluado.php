<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Datos;

use App\Dominios\Rutas\Enums\EstadoGeocercaPunto;
use Carbon\CarbonImmutable;

/**
 * Punto de rastreo ya evaluado contra el área permitida (entrada de la máquina de estado y alertas).
 */
final readonly class PuntoEvaluado
{
    public function __construct(
        public int $id,
        public CarbonImmutable $capturadoEn,
        public float $latitud,
        public float $longitud,
        public ?float $precisionMetros,
        public bool $simulada,
        public EstadoGeocercaPunto $estado,
        public ?float $distanciaAreaMetros,
        public float $toleranciaAplicadaMetros,
        public bool $saltoImposible = false,
        public ?float $velocidadCalculadaMps = null,
    ) {}
}
