<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Error del protocolo de sincronización con código estable (`sincronizacion.<motivo>`).
 * Nunca se usa para rechazar una operación por reglas de negocio (esas quedan en revisión, ADR 0006).
 */
final class ErrorSincronizacion extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, int $estado = 422, ?array $detalles = null)
    {
        parent::__construct($estado, 'sincronizacion.'.$motivo, $mensaje, $detalles);
    }
}
