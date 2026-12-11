<?php

namespace App\Dominios\Originacion\Excepciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Transición de estado no permitida por la tabla de EstadoSolicitud (409).
 */
final class TransicionInvalida extends RuntimeException
{
    public function __construct(public readonly EstadoSolicitud $origen, public readonly EstadoSolicitud $destino, string $folio = '')
    {
        parent::__construct(trim("Transición no permitida en la solicitud {$folio}: {$origen->value} → {$destino->value}."));
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'codigo' => 'transicion_invalida',
            'estado_actual' => $this->origen->value,
            'estado_solicitado' => $this->destino->value,
            'permitidos' => array_map(fn (EstadoSolicitud $e) => $e->value, $this->origen->siguientes()),
        ], 409);
    }
}
