<?php

namespace App\Dominios\Contabilidad\Excepciones;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Violación de una regla contable de negocio. Se responde como 422 en la API.
 */
class ErrorContable extends RuntimeException
{
    protected string $codigo = 'contabilidad.error';

    protected int $estadoHttp = 422;

    public function codigo(): string
    {
        return $this->codigo;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'codigo' => $this->codigo,
        ], $this->estadoHttp);
    }
}
