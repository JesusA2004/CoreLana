<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Datos;

use App\Dominios\Cobranza\Enums\CanalGestion;
use Carbon\CarbonImmutable;

/**
 * Datos de una gestión de cobranza (API en línea o operación offline sincronizada).
 * Las coordenadas son geográficas (no dinero): float permitido; se guardan en PostGIS.
 */
final readonly class DatosGestion
{
    public function __construct(
        public int $creditoId,
        public CanalGestion $canal,
        public string $resultado,
        public CarbonImmutable $fechaGestion,
        public ?string $comentario = null,
        public ?float $latitud = null,
        public ?float $longitud = null,
        public ?string $precisionMetros = null,
        public ?int $visitaCampoId = null,
        public bool $offline = false,
        public ?string $uuidCliente = null,
        public ?int $operacionOfflineId = null,
        public ?string $siguienteAccion = null,
        public ?string $siguienteAccionFecha = null,
        public ?DatosPromesa $promesa = null,
    ) {}
}
