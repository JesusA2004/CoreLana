<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Encabezado de un movimiento a registrar en el libro.
 *
 * @phpstan-type Meta array<string, mixed>
 */
final readonly class DatosMovimiento
{
    /**
     * @param  array<string, mixed>|null  $metadatos
     */
    public function __construct(
        public TipoMovimientoCredito $tipo,
        public BigDecimal $monto,
        public CarbonImmutable $fechaValor,
        public string $origenTipo,
        public string $origenUuid,
        public ?ClaseTransaccion $clase = null,
        public ?string $operacion = null,
        public ?int $operadoPor = null,
        public ?int $cajaId = null,
        public ?int $sesionCajaId = null,
        public ?int $rutaId = null,
        public ?int $coberturaId = null,
        public ?int $movimientoReversadoId = null,
        public ?string $motivo = null,
        public ?int $autorizadoPor = null,
        public ?string $estrategiaExcedente = null,
        public ?BigDecimal $excedente = null,
        public ?array $metadatos = null,
    ) {}
}
