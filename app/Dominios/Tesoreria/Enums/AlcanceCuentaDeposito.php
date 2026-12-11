<?php

namespace App\Dominios\Tesoreria\Enums;

/**
 * Ámbito de una configuración de cuenta de depósito para clientes. Al resolver gana la de
 * mayor prioridad (más específica): producto+sucursal > sucursal > producto > región > empresa.
 */
enum AlcanceCuentaDeposito: string
{
    case ProductoSucursal = 'producto_sucursal';
    case Sucursal = 'sucursal';
    case Producto = 'producto';
    case Region = 'region';
    case Empresa = 'empresa';

    public function prioridad(): int
    {
        return match ($this) {
            self::ProductoSucursal => 50,
            self::Sucursal => 40,
            self::Producto => 30,
            self::Region => 20,
            self::Empresa => 10,
        };
    }

    public static function deducir(?int $regionId, ?int $sucursalId, ?int $productoId): self
    {
        return match (true) {
            $sucursalId !== null && $productoId !== null => self::ProductoSucursal,
            $sucursalId !== null => self::Sucursal,
            $productoId !== null => self::Producto,
            $regionId !== null => self::Region,
            default => self::Empresa,
        };
    }

    public function clave(?int $regionId, ?int $sucursalId, ?int $productoId): string
    {
        return match ($this) {
            self::ProductoSucursal => "producto_sucursal:{$productoId}:{$sucursalId}",
            self::Sucursal => "sucursal:{$sucursalId}",
            self::Producto => "producto:{$productoId}",
            self::Region => "region:{$regionId}",
            self::Empresa => 'empresa',
        };
    }
}
