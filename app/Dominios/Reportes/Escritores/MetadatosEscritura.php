<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Escritores;

use App\Dominios\Reportes\Datos\DisenoReporte;
use Carbon\CarbonImmutable;

/** Datos de presentación comunes a los escritores (marca, títulos, filtros). */
final readonly class MetadatosEscritura
{
    /**
     * @param  list<list<string|null>>|null  $filasTitulo  encabezado fijo (layouts Lendus)
     * @param  list<array{0: string, 1: string}>  $filtros  resumen legible [etiqueta, valor]
     */
    public function __construct(
        public DisenoReporte $diseno,
        public string $nombreHoja,
        public string $nombreReporte,
        public string $empresaNombre,
        public string $empresaRazonSocial,
        public ?string $empresaRfc,
        public CarbonImmutable $generadoEn,
        public string $generadoPor,
        public ?array $filasTitulo = null,
        public array $filtros = [],
        public string $colorMarca = '0F766E',
        public ?string $logoDataUri = null,
        public int $limitePdf = 5000,
    ) {}
}
