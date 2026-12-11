<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Datos;

/**
 * Límites efectivos de integrantes y su origen (politica | configuracion | omision).
 */
final readonly class LimitesIntegrantes
{
    public function __construct(
        public int $minimo,
        public int $maximo,
        public bool $permiteMultiplesGrupos,
        public string $origen,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return ['minimo' => $this->minimo, 'maximo' => $this->maximo, 'permite_multiples_grupos' => $this->permiteMultiplesGrupos, 'origen' => $this->origen];
    }
}
