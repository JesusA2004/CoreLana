<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

use Carbon\CarbonImmutable;

/**
 * Respuesta del banco/adaptador: exitoso (liquidada, con clave de rastreo), rechazado (con motivo) o
 * pendiente (en tránsito: se confirma después por consulta o por importación de confirmación).
 */
final readonly class RespuestaDispersion
{
    public const EXITOSO = 'exitoso';

    public const RECHAZADO = 'rechazado';

    public const PENDIENTE = 'pendiente';

    /**
     * @param  array<string, mixed>  $resumen  sin secretos
     */
    public function __construct(
        public string $estado,
        public ?string $claveRastreo = null,
        public ?string $motivo = null,
        public ?CarbonImmutable $fechaLiquidacion = null,
        public array $resumen = [],
    ) {
        if (! in_array($estado, [self::EXITOSO, self::RECHAZADO, self::PENDIENTE], true)) {
            throw new \InvalidArgumentException("Estado de dispersión inválido: {$estado}");
        }
        if ($estado === self::EXITOSO && ($claveRastreo === null || $claveRastreo === '')) {
            throw new \InvalidArgumentException('Una dispersión exitosa requiere clave de rastreo.');
        }
    }
}
