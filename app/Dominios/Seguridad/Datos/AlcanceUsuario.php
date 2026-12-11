<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Datos;

/**
 * Unidades organizacionales donde un usuario tiene un permiso (para filtrar listados).
 * total = true significa toda la empresa.
 */
final readonly class AlcanceUsuario
{
    /**
     * @param  list<int>  $regiones
     * @param  list<int>  $zonas
     * @param  list<int>  $sucursales
     * @param  list<int>  $nodos
     * @param  list<int>  $cajas
     */
    public function __construct(
        public bool $total,
        public array $regiones = [],
        public array $zonas = [],
        public array $sucursales = [],
        public array $nodos = [],
        public array $cajas = [],
    ) {}

    public function vacio(): bool
    {
        return ! $this->total && $this->regiones === [] && $this->zonas === [] && $this->sucursales === []
            && $this->nodos === [] && $this->cajas === [];
    }
}
