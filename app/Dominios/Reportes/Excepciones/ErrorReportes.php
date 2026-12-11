<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Cortes y Reportes violada. Código estable `reportes.<motivo>`; HTTP 422 por
 * omisión (409 en conflictos de estado).
 */
final class ErrorReportes extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'reportes.'.$motivo, $mensaje, $detalles);
    }

    public static function estadoInvalido(string $recurso, string $actual, string $accion): self
    {
        return new self('estado_invalido', "No se puede {$accion} {$recurso} en estado {$actual}.", ['estado' => $actual], 409);
    }
}
