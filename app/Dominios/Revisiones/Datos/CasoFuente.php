<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Datos;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Fotografía de un pendiente según su dominio dueño (lo que la bandeja indexa).
 */
final readonly class CasoFuente
{
    /**
     * @param  list<int>  $involucrados  otros usuarios que no pueden resolver (segregación), además de generadoPor
     * @param  array<string, string>  $referencias  uuids/folios relacionados (sin PII)
     */
    public function __construct(
        public string $tipo,
        public string $fuenteUuid,
        public bool $pendiente,
        public ?int $sucursalId,
        public ?int $rutaId,
        public ?BigDecimal $monto,
        public ?int $generadoPor,
        public CarbonImmutable $ocurridoEn,
        public string $motivo,
        public string $resumen,
        public int $prioridad = 2,
        public array $involucrados = [],
        public array $referencias = [],
    ) {}

    /** @return list<int> */
    public function excluidosDeResolver(): array
    {
        return array_values(array_unique(array_filter([$this->generadoPor, ...$this->involucrados], fn ($v) => $v !== null)));
    }
}
