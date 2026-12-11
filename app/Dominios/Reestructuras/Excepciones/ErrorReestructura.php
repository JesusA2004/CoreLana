<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Reestructuras violada. Código estable `reestructuras.<motivo>`; HTTP 422 por
 * defecto, 409 en conflictos de estado/proceso, 404 si no existe.
 */
final class ErrorReestructura extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'reestructuras.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrada(string $que = 'Solicitud de reestructura'): self
    {
        return new self('no_encontrada', "{$que} no encontrada.", null, 404);
    }

    public static function transicionInvalida(string $desde, string $hacia): self
    {
        return new self('transicion_invalida', "La solicitud no puede pasar de {$desde} a {$hacia}.", ['desde' => $desde, 'hacia' => $hacia], 409);
    }
}
