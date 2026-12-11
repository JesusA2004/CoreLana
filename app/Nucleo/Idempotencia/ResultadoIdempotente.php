<?php

namespace App\Nucleo\Idempotencia;

final readonly class ResultadoIdempotente
{
    /**
     * @param  array<string, mixed>  $respuesta
     */
    public function __construct(
        public array $respuesta,
        public bool $repetida,
        public ?string $recursoTipo = null,
        public ?int $recursoId = null,
    ) {}
}
