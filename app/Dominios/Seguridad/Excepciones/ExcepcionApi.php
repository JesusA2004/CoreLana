<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Excepciones;

use App\Dominios\Seguridad\Http\ErroresApi;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Error de negocio de la API con código estable. Se renderiza con el sobre estándar
 * { "error": { "codigo", "mensaje", "detalles", "id_correlacion" } } (docs/api.md).
 */
class ExcepcionApi extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $detalles
     * @param  array<string, string|int>  $cabeceras  p. ej. Retry-After en un 429
     */
    public function __construct(
        public readonly int $estado,
        public readonly string $codigo,
        string $mensaje,
        public readonly ?array $detalles = null,
        public readonly array $cabeceras = [],
    ) {
        parent::__construct($mensaje);
    }

    public function render(): JsonResponse
    {
        return ErroresApi::respuesta($this->estado, $this->codigo, $this->getMessage(), $this->detalles, $this->cabeceras);
    }
}
