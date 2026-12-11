<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Entrega de desembolso en efectivo capturada por el gestor en campo (posiblemente offline).
 * `uuidOperacion` es el uuid de la operación offline: la llave de idempotencia (ADR 0006).
 * Monto como CADENA decimal (un float se rechaza).
 */
final readonly class DatosDesembolsoCampo
{
    public BigDecimal $monto;

    /**
     * @param  array<string, mixed>  $metadatos  sin PII (dispositivo, precisión GPS, versión de app...)
     */
    public function __construct(
        public string $uuidOperacion,
        public string $solicitudUuid,
        public User $gestor,
        public string $fechaEntrega,
        mixed $monto,
        public ?string $cajaUuid = null,
        public ?int $rutaId = null,
        public ?int $coberturaId = null,
        public array $metadatos = [],
    ) {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuidOperacion)) {
            throw new InvalidArgumentException('uuid de operación offline inválido.');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaEntrega)) {
            throw new InvalidArgumentException('Fecha de entrega inválida (aaaa-mm-dd).');
        }
        try {
            $this->monto = Decimal::desdeEntrada($monto)->toScale(2, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException $e) {
            throw new InvalidArgumentException('El monto admite máximo 2 decimales.');
        }
    }
}
