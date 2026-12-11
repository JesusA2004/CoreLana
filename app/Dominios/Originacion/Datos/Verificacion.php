<?php

namespace App\Dominios\Originacion\Datos;

use App\Dominios\Originacion\Enums\ResultadoVerificacion;
use App\Dominios\Originacion\Enums\TipoVerificacion;

/**
 * Resultado de una verificación sobre una persona (titular o aval).
 */
final readonly class Verificacion
{
    /**
     * @param  list<string>  $mensajes
     * @param  array<string, mixed>  $detalle  Sin PII; para bloqueos solo tipo/alcance
     */
    public function __construct(
        public TipoVerificacion $tipo,
        public ResultadoVerificacion $resultado,
        public int $personaId,
        public array $mensajes = [],
        public array $detalle = [],
    ) {}

    public function rechaza(): bool
    {
        return $this->resultado === ResultadoVerificacion::Rechazada;
    }

    public function observa(): bool
    {
        return $this->resultado === ResultadoVerificacion::Observada;
    }
}
