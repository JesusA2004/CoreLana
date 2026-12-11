<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Datos;

/**
 * Resultado de validar si un grupo puede iniciar un ciclo / solicitar crédito.
 * Motivos (códigos estables): estado, integrantes_insuficientes, integrantes_excedidos, sin_presidenta,
 * integrantes_bloqueadas, persona_inactiva, ciclo_abierto.
 */
final readonly class ResultadoElegibilidadGrupo
{
    /**
     * @param  list<string>  $motivos
     * @param  list<array{integrante_uuid: string, persona_uuid: string, bloqueos: list<array<string, mixed>>}>  $bloqueadas
     */
    public function __construct(
        public bool $elegible,
        public array $motivos,
        public int $integrantesActivas,
        public LimitesIntegrantes $limites,
        public array $bloqueadas = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'elegible' => $this->elegible,
            'motivos' => $this->motivos,
            'integrantes_activas' => $this->integrantesActivas,
            'limites' => $this->limites->aArreglo(),
            'bloqueadas' => $this->bloqueadas,
        ];
    }
}
