<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Gastos violada. Código estable `gastos.<motivo>`; HTTP 422 por omisión
 * (409 en conflictos de estado). Revierte la transacción del llamador.
 */
final class ErrorGasto extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'gastos.'.$motivo, $mensaje, $detalles);
    }

    public static function estadoInvalido(string $actual, string $accion): self
    {
        return new self('estado_invalido', "No se puede {$accion} un gasto en estado {$actual}.", ['estado' => $actual], 409);
    }
}
