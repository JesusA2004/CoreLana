<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Error de negocio del dominio Rutas con código estable (`rutas.<motivo>`).
 * Se renderiza con el sobre estándar de errores de la API.
 */
final class ErrorRutas extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, int $estado = 422, ?array $detalles = null)
    {
        parent::__construct($estado, 'rutas.'.$motivo, $mensaje, $detalles);
    }
}
