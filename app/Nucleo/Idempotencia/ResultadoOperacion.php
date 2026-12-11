<?php

namespace App\Nucleo\Idempotencia;

/**
 * Lo que devuelve una operación protegida: respuesta serializable (solo escalares/arrays,
 * montos como cadenas decimales) y el recurso principal creado o afectado.
 */
final readonly class ResultadoOperacion
{
    /**
     * @param  array<string, mixed>  $respuesta
     */
    public function __construct(
        public array $respuesta,
        public ?string $recursoTipo = null,
        public ?int $recursoId = null,
    ) {}
}
