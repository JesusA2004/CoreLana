<?php

namespace App\Nucleo\Seguridad;

/**
 * Dónde ocurre una operación dentro de la jerarquía organizacional.
 * El Autorizador valida que el usuario tenga asignación que cubra este ámbito
 * (una asignación en un nivel superior cubre los inferiores).
 */
final readonly class AmbitoOperacion
{
    public function __construct(
        public int $empresaId,
        public ?int $regionId = null,
        public ?int $zonaId = null,
        public ?int $sucursalId = null,
        public ?int $nodoId = null,
        public ?int $cajaId = null,
    ) {}

    public static function empresa(int $empresaId): self
    {
        return new self($empresaId);
    }
}
