<?php

namespace App\Nucleo\Idempotencia;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 409: clave de idempotencia reutilizada con contenido distinto o inválida (docs/api.md).
 */
final class ConflictoIdempotencia extends HttpException
{
    public function __construct(string $mensaje)
    {
        parent::__construct(409, $mensaje);
    }
}
