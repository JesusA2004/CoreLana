<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Datos;

use Brick\Math\BigDecimal;

/**
 * Exposición de una fuente: saldo asignado activo y su participación en la cartera asignada total
 * (concentración), contra sus límites, más la cobertura de aforo con cartera en garantía.
 * Porcentajes como fracción con escala 6 (0.250000 = 25 %).
 */
final readonly class ConcentracionFuente
{
    /**
     * @param  array<string, string>  $porSucursal  uuid de sucursal => fracción de la exposición de la fuente
     * @param  array<string, string>  $porProducto  uuid de producto => fracción de la exposición de la fuente
     */
    public function __construct(
        public string $fuenteUuid,
        public string $clave,
        public BigDecimal $exposicion,
        public int $creditos,
        public BigDecimal $participacion,
        public ?BigDecimal $limiteExposicion,
        public ?BigDecimal $porcentajeCarteraElegible,
        public bool $excedeLimite,
        public BigDecimal $pasivoVigente,
        public BigDecimal $carteraEnGarantia,
        public ?BigDecimal $coberturaAforo,
        public ?bool $aforoCumplido,
        public array $porSucursal = [],
        public array $porProducto = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'fuente_uuid' => $this->fuenteUuid,
            'clave' => $this->clave,
            'exposicion' => (string) $this->exposicion,
            'creditos' => $this->creditos,
            'participacion' => (string) $this->participacion,
            'limite_exposicion' => $this->limiteExposicion !== null ? (string) $this->limiteExposicion : null,
            'porcentaje_cartera_elegible' => $this->porcentajeCarteraElegible !== null ? (string) $this->porcentajeCarteraElegible : null,
            'excede_limite' => $this->excedeLimite,
            'pasivo_vigente' => (string) $this->pasivoVigente,
            'cartera_en_garantia' => (string) $this->carteraEnGarantia,
            'cobertura_aforo' => $this->coberturaAforo !== null ? (string) $this->coberturaAforo : null,
            'aforo_cumplido' => $this->aforoCumplido,
            'por_sucursal' => $this->porSucursal,
            'por_producto' => $this->porProducto,
        ];
    }
}
