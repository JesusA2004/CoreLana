<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Migración violada. Código estable `migracion.<motivo>`; HTTP 422 por defecto,
 * 409 en conflictos de estado, 404 si no existe.
 */
final class ErrorMigracion extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'migracion.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $que = 'Lote de migración'): self
    {
        return new self('no_encontrado', "{$que} no encontrado.", null, 404);
    }

    public static function transicionInvalida(string $desde, string $hacia): self
    {
        return new self('transicion_invalida', "El lote no puede pasar de {$desde} a {$hacia}.", ['desde' => $desde, 'hacia' => $hacia], 409);
    }
}
