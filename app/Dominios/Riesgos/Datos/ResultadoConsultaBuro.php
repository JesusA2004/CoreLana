<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Datos;

use App\Dominios\Riesgos\Modelos\ConsultaBuro;

/**
 * Consulta entregada al llamador: nueva o reutilizada dentro de la ventana de reutilización.
 */
final readonly class ResultadoConsultaBuro
{
    public function __construct(
        public ConsultaBuro $consulta,
        public bool $reutilizada,
    ) {}
}
