<?php

namespace App\Nucleo\Tenancy;

use RuntimeException;

final class SinContextoEmpresa extends RuntimeException
{
    public function __construct(string $mensaje = 'Operación sin empresa en contexto: acceso denegado por aislamiento multiempresa.')
    {
        parent::__construct($mensaje);
    }
}
