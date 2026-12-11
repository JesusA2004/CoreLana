<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Error del dominio Pagos con código estable `pagos.<motivo>`. 422 por defecto, 404 si no existe,
 * 409 en conflictos de estado. Nunca se usa para rechazar un cobro por reglas de negocio (ADR 0006):
 * solo entradas inválidas, seguridad o transiciones administrativas.
 */
final class ErrorPago extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'pagos.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $que = 'Pago'): self
    {
        return new self('no_encontrado', "{$que} no encontrado.", null, 404);
    }

    public static function transicionInvalida(string $desde, string $hacia): self
    {
        return new self('transicion_invalida', "El pago no puede pasar de {$desde} a {$hacia}.", ['desde' => $desde, 'hacia' => $hacia], 409);
    }
}
