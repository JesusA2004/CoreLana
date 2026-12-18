<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Enums;

/**
 * Catálogos del sistema de origen que se traducen a CoreLana (mapeos_migracion).
 * destino_id: sucursal → sucursales.id, producto → versiones_producto.id, usuario → users.id,
 * puesto → puestos.id, cliente → personas.id (automático). destino_valor: frecuencia, estatus.
 */
enum TipoMapeo: string
{
    case Sucursal = 'sucursal';
    case Producto = 'producto';
    case Frecuencia = 'frecuencia';
    case Usuario = 'usuario';
    case Estatus = 'estatus';
    case Puesto = 'puesto';
    case Cliente = 'cliente';
}
