<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use Brick\Math\BigDecimal;

/**
 * Respuesta normalizada de un proveedor de buró. `cuerpoCrudo` es el documento original del
 * proveedor (se almacena cifrado; nunca se registra en logs).
 */
final readonly class RespuestaBuro
{
    /**
     * @param  list<string>  $alertas
     */
    public function __construct(
        public EstadoConsultaBuro $estado,
        public ?int $score = null,
        public ?int $numCuentasAbiertas = null,
        public ?BigDecimal $saldoTotal = null,
        public ?int $peorAtrasoDias = null,
        public ?string $mopMaximo = null,
        public ?int $consultas6m = null,
        public array $alertas = [],
        public bool $hitPld = false,
        public ?string $folioProveedor = null,
        public ?string $cuerpoCrudo = null,
        public string $tipoContenido = 'application/json',
        public ?string $codigoError = null,
        public ?string $mensajeError = null,
    ) {}

    public static function fallida(string $codigo, string $mensaje, ?string $cuerpoCrudo = null): self
    {
        return new self(EstadoConsultaBuro::Fallida, cuerpoCrudo: $cuerpoCrudo, codigoError: $codigo, mensajeError: mb_substr($mensaje, 0, 300));
    }

    public function __debugInfo(): array
    {
        return ['estado' => $this->estado->value, 'score' => $this->score, 'codigoError' => $this->codigoError, 'cuerpoCrudo' => '[oculto]'];
    }
}
