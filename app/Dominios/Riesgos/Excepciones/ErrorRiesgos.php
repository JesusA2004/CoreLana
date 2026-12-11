<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Riesgos violada. Código estable `riesgos.<motivo>`; HTTP 422 por defecto
 * (409 conflictos de estado, 404 inexistente, 429 límite diario). Nunca incluye PII ni credenciales.
 */
final class ErrorRiesgos extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'riesgos.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $recurso): self
    {
        return new self($recurso.'_no_encontrado', 'Recurso no encontrado.', null, 404);
    }

    public static function conflicto(string $motivo, string $mensaje): self
    {
        return new self($motivo, $mensaje, null, 409);
    }
}
