<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Datos;

/**
 * Integrantes activas por sexo, derivado de personas_fisicas.sexo (no se almacena).
 * Lendus: columnas «H» y «M» de Colocación y Analítico de Saldos.
 */
final readonly class ConteoSexo
{
    public function __construct(
        public int $hombres,
        public int $mujeres,
        public int $otros,
        public int $sinDato,
    ) {}

    public function total(): int
    {
        return $this->hombres + $this->mujeres + $this->otros + $this->sinDato;
    }

    /**
     * @return array<string, int>
     */
    public function aArreglo(): array
    {
        return ['hombres' => $this->hombres, 'mujeres' => $this->mujeres, 'otros' => $this->otros, 'sin_dato' => $this->sinDato, 'total' => $this->total()];
    }
}
