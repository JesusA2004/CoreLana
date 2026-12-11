<?php

namespace App\Dominios\Originacion\Excepciones;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error de negocio de Originación: 422 (validación/política) o 409 (estado/conflicto).
 * Respuesta: { message, codigo, errors? }.
 */
final class ErrorOriginacion extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errores
     */
    public function __construct(string $mensaje, public readonly string $codigo = 'regla_negocio', public readonly array $errores = [], public readonly int $estadoHttp = 422)
    {
        parent::__construct($mensaje);
    }

    /**
     * @param  array<string, list<string>>  $errores
     */
    public static function validacion(array $errores, string $mensaje = 'La solicitud no cumple las reglas de originación.', string $codigo = 'validacion'): self
    {
        return new self($mensaje, $codigo, $errores, 422);
    }

    public static function conflicto(string $mensaje, string $codigo = 'conflicto_estado'): self
    {
        return new self($mensaje, $codigo, [], 409);
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'message' => $this->getMessage(),
            'codigo' => $this->codigo,
            'errors' => $this->errores ?: null,
        ]), $this->estadoHttp);
    }
}
