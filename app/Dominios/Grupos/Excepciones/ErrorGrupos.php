<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Grupos violada. Código estable `grupos.<motivo>`; HTTP 422 (409 en conflictos
 * de estado, 404 si no existe).
 */
final class ErrorGrupos extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'grupos.'.$motivo, $mensaje, $detalles);
    }
}
