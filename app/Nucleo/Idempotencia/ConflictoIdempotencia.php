<?php

namespace App\Nucleo\Idempotencia;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 422: clave reutilizada con contenido distinto o clave inválida.
 */
final class ConflictoIdempotencia extends HttpException
{
    public function __construct(string $mensaje)
    {
        parent::__construct(422, $mensaje);
    }
}
