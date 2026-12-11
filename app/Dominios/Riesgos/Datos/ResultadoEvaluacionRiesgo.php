<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use App\Dominios\Riesgos\Enums\ResultadoRiesgo;

/**
 * Resultado del motor de políticas de riesgo. `resultado->value` es compatible con
 * App\Dominios\Originacion\Enums\DecisionSugerida (aprobar | revisar | rechazar).
 */
final readonly class ResultadoEvaluacionRiesgo
{
    /**
     * @param  list<MotivoRiesgo>  $motivos
     * @param  array<string, string|null>  $variables
     */
    public function __construct(
        public ResultadoRiesgo $resultado,
        public array $motivos,
        public array $variables,
        public int $politicaId,
        public string $politicaUuid,
        public string $politicaClave,
        public int $politicaVersion,
        public ?int $consultaBuroId,
        public ?int $evaluacionId = null,
        public ?string $evaluacionUuid = null,
    ) {}

    /** @return list<string> */
    public function explicaciones(): array
    {
        return array_map(fn (MotivoRiesgo $m) => $m->explicacion, $this->motivos);
    }
}
