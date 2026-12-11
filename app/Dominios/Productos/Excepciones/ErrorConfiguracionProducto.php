<?php

namespace App\Dominios\Productos\Excepciones;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error de negocio del dominio Productos con lista de errores por campo.
 * Se renderiza como 422 (validación) o 409 (conflicto de estado) en la API.
 */
final class ErrorConfiguracionProducto extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errores
     */
    public function __construct(string $mensaje, public readonly array $errores = [], public readonly int $estadoHttp = 422)
    {
        parent::__construct($mensaje);
    }

    /**
     * @param  array<string, list<string>>  $errores
     */
    public static function validacion(array $errores, string $mensaje = 'La configuración del producto no es válida.'): self
    {
        return new self($mensaje, $errores, 422);
    }

    public static function conflicto(string $mensaje): self
    {
        return new self($mensaje, [], 409);
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $this->getMessage(),
            'errors' => $this->errores ?: null,
        ]), $this->estadoHttp);
    }
}
