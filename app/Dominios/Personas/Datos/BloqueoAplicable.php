<?php

namespace App\Dominios\Personas\Datos;

use App\Dominios\Personas\Modelos\BloqueoPersona;

/**
 * Bloqueo vigente que impide una operación. Para bloqueos corporativos de otra
 * empresa solo se revela el tipo (no motivo, no persona, no uuid de la otra empresa).
 */
final readonly class BloqueoAplicable
{
    public function __construct(
        public string $tipo,
        public string $alcance,
        public bool $deOtraEmpresa,
        public ?string $uuid,
        public ?string $motivo,
        public ?string $vigenteHasta,
    ) {}

    public static function propio(BloqueoPersona $b): self
    {
        return new self($b->tipo->value, $b->alcance->value, false, $b->uuid, $b->motivo, $b->vigente_hasta?->toIso8601String());
    }

    public static function corporativo(BloqueoPersona $b): self
    {
        return new self($b->tipo->value, $b->alcance->value, true, null, null, $b->vigente_hasta?->toIso8601String());
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'tipo' => $this->tipo,
            'alcance' => $this->alcance,
            'de_otra_empresa' => $this->deOtraEmpresa,
            'uuid' => $this->uuid,
            'motivo' => $this->motivo,
            'vigente_hasta' => $this->vigenteHasta,
        ];
    }
}
