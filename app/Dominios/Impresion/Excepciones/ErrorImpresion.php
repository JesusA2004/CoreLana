<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Excepciones;

use RuntimeException;

/** Regla de negocio del dominio Impresión con código estable (→ 422). */
final class ErrorImpresion extends RuntimeException
{
    public function __construct(public readonly string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}
