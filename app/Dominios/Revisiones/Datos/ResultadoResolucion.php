<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Datos;

/**
 * Lo que devolvió el dominio dueño al ejecutar una acción. Si el caso quedó atendido lo decide la bandeja
 * volviendo a leer FuenteCasosRevision::caso() (no este resultado).
 */
final readonly class ResultadoResolucion
{
    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     * @param  array<string, string>  $referencias
     */
    public function __construct(
        public string $estadoFuente,
        public array $observaciones = [],
        public array $referencias = [],
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return ['estado_fuente' => $this->estadoFuente, 'observaciones' => $this->observaciones, 'referencias' => (object) $this->referencias];
    }
}
