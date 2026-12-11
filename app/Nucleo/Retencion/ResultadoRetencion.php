<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

/** Resultado de aplicar (o simular) una política de retención. */
final readonly class ResultadoRetencion
{
    public function __construct(
        public string $politica,
        public string $tabla,
        public bool $ejecutado,
        public string $resultado,
        public int $candidatas,
        public int $eliminadas,
        public int $lotes,
        public ?string $desde,
        public string $hasta,
        public int $duracionMs,
        public ?string $error,
        public string $registroUuid,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'politica' => $this->politica,
            'tabla' => $this->tabla,
            'modo' => $this->ejecutado ? 'ejecucion' : 'simulacion',
            'resultado' => $this->resultado,
            'filas_candidatas' => $this->candidatas,
            'filas_eliminadas' => $this->eliminadas,
            'lotes' => $this->lotes,
            'desde' => $this->desde,
            'hasta' => $this->hasta,
            'duracion_ms' => $this->duracionMs,
            'error' => $this->error,
            'registro' => $this->registroUuid,
        ];
    }
}
