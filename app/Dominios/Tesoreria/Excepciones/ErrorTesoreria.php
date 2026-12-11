<?php

namespace App\Dominios\Tesoreria\Excepciones;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Violación de una regla de negocio de tesorería. Se responde como 422 (o el estado indicado)
 * con un código estable para el cliente.
 */
class ErrorTesoreria extends RuntimeException
{
    public function __construct(string $mensaje, protected string $codigo = 'tesoreria.error', protected int $estadoHttp = 422)
    {
        parent::__construct($mensaje);
    }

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
