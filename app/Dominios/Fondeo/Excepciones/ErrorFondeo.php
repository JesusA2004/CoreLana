<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Fondeo violada. Código estable `fondeo.<motivo>`; HTTP 422 (409 en conflictos
 * de estado/concurrencia, 404 si no existe). Los dominios que llaman a los servicios de Fondeo deben
 * dejar que la excepción revierta SU transacción.
 */
final class ErrorFondeo extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'fondeo.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $recurso): self
    {
        return new self($recurso.'_no_encontrada', ucfirst(str_replace('_', ' ', $recurso)).' no encontrada.', null, 404);
    }
}
