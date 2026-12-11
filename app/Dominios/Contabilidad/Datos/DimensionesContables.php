<?php

namespace App\Dominios\Contabilidad\Datos;

/**
 * Dimensiones analíticas de una partida. Los ids son internos (sucursales y nodos de
 * Organización, productos de Productos). centroCosto es la CLAVE del centro de costos.
 * versionProductoId solo se usa para elegir la regla de contabilización.
 */
final readonly class DimensionesContables
{
    public function __construct(
        public ?int $sucursalId = null,
        public ?int $nodoId = null,
        public ?int $productoId = null,
        public ?int $versionProductoId = null,
        public ?string $centroCosto = null,
    ) {}

    /**
     * @return array{sucursal_id: int|null, nodo_id: int|null, producto_id: int|null, version_producto_id: int|null, centro_costo: string|null}
     */
    public function aArreglo(): array
    {
        return [
            'sucursal_id' => $this->sucursalId,
            'nodo_id' => $this->nodoId,
            'producto_id' => $this->productoId,
            'version_producto_id' => $this->versionProductoId,
            'centro_costo' => $this->centroCosto,
        ];
    }
}
