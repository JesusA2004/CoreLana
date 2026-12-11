<?php

namespace App\Dominios\Personas\Excepciones;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Violación de una regla de negocio del dominio Personas (422 por defecto).
 */
class ReglaNegocioPersonas extends HttpException
{
    public function __construct(string $mensaje, int $estado = 422)
    {
        parent::__construct($estado, $mensaje);
    }
}
