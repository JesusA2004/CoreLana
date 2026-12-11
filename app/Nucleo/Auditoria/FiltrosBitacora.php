<?php

declare(strict_types=1);

namespace App\Nucleo\Auditoria;

use Carbon\CarbonImmutable;

/**
 * Filtros de la consulta de bitácora. `desde`/`hasta` son obligatorios en la búsqueda general
 * (rango semiabierto [desde, hasta)) para que PostgreSQL pode particiones; en el historial de
 * una entidad son opcionales (el índice parcial por recurso_uuid acota cada partición).
 */
final readonly class FiltrosBitacora
{
    /**
     * @param  list<string>  $recursoTipos  clases (morph) aceptadas para la entidad
     */
    public function __construct(
        public int $empresaId,
        public ?CarbonImmutable $desde = null,
        public ?CarbonImmutable $hasta = null,
        public ?int $usuarioId = null,
        public ?string $accionPrefijo = null,
        public array $recursoTipos = [],
        public ?string $recursoUuid = null,
        public ?string $ip = null,
        public ?string $correlacion = null,
        public int $porPagina = 50,
        public ?string $cursor = null,
    ) {}
}
