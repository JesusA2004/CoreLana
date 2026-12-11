<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use App\Dominios\Riesgos\Enums\ResultadoRiesgo;

/**
 * Regla de política incumplida (o sin dato) con su explicación para el analista.
 */
final readonly class MotivoRiesgo
{
    public function __construct(
        public string $clave,
        public string $variable,
        public string $operador,
        public string $umbral,
        public ?string $observado,
        public ResultadoRiesgo $resultado,
        public string $explicacion,
    ) {}

    /**
     * @return array{clave: string, variable: string, operador: string, umbral: string, observado: string|null, resultado: string, explicacion: string}
     */
    public function aArreglo(): array
    {
        return [
            'clave' => $this->clave,
            'variable' => $this->variable,
            'operador' => $this->operador,
            'umbral' => $this->umbral,
            'observado' => $this->observado,
            'resultado' => $this->resultado->value,
            'explicacion' => $this->explicacion,
        ];
    }
}
