<?php

namespace App\Dominios\Originacion\Datos;

use App\Dominios\Originacion\Enums\DecisionSugerida;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use Brick\Math\BigDecimal;

final readonly class ResultadoReglas
{
    /**
     * @param  list<array{regla: ReglaEvaluacion, observado: BigDecimal|null, cumplida: bool, puntaje: int}>  $detalle
     */
    public function __construct(
        public int $puntajeTotal,
        public DecisionSugerida $decision,
        public array $detalle,
    ) {}
}
