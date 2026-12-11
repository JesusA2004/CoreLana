<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

/**
 * Resultado de una entrega de campo: aplicada | aplicada_con_observacion | en_revision, con observaciones.
 * Repetir la misma operación (mismo uuid) devuelve el resultado guardado (`repetida = true`).
 */
final readonly class ResultadoDesembolsoCampo
{
    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     */
    public function __construct(
        public string $recepcionUuid,
        public string $estado,
        public array $observaciones = [],
        public ?string $desembolsoUuid = null,
        public ?string $creditoUuid = null,
        public bool $repetida = false,
    ) {}
}
