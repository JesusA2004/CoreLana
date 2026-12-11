<?php

namespace App\Dominios\Contabilidad\Datos;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Encabezado de una póliza a crear en borrador.
 */
final readonly class DatosPoliza
{
    public function __construct(
        public TipoPoliza $tipo,
        public CarbonImmutable $fechaContable,
        public string $concepto,
        public ?string $moneda = null,
        public ?BigDecimal $tipoCambio = null,
        public ?int $creadaPor = null,
        public ?string $eventoTipo = null,
        public ?string $eventoUuid = null,
        public ?string $hashEvento = null,
        public ?int $reglaId = null,
    ) {}
}
