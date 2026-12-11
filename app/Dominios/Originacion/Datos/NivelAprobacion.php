<?php

namespace App\Dominios\Originacion\Datos;

use App\Dominios\Originacion\Catalogos;

final readonly class NivelAprobacion
{
    public function __construct(
        public string $instancia,
        public ?int $nivel,
        public int $aprobacionesRequeridas,
        public string $origen,
    ) {}

    public function requiereComite(): bool
    {
        return $this->instancia === Catalogos::INSTANCIA_COMITE;
    }
}
