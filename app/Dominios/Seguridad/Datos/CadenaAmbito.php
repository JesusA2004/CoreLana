<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Datos;

/**
 * Ámbito resuelto con TODOS sus ancestros (caja → nodo → sucursal → zona → región → empresa).
 */
final readonly class CadenaAmbito
{
    public function __construct(
        public int $empresaId,
        public ?int $regionId = null,
        public ?int $zonaId = null,
        public ?int $sucursalId = null,
        public ?int $nodoId = null,
        public ?int $cajaId = null,
    ) {}

    public function esSoloEmpresa(): bool
    {
        return $this->regionId === null && $this->zonaId === null && $this->sucursalId === null
            && $this->nodoId === null && $this->cajaId === null;
    }
}
