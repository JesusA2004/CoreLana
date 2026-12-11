<?php

namespace App\Dominios\Productos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Productos. Toda acción (incluidas consultas,
 * simulación y exportación) tiene permiso propio.
 */
final class Permisos implements CatalogoPermisos
{
    public const PRODUCTO_VER = 'productos.producto.ver';

    public const PRODUCTO_CREAR = 'productos.producto.crear';

    public const PRODUCTO_EDITAR = 'productos.producto.editar';

    public const PRODUCTO_SUSPENDER = 'productos.producto.suspender';

    public const PRODUCTO_REACTIVAR = 'productos.producto.reactivar';

    public const PRODUCTO_RETIRAR = 'productos.producto.retirar';

    public const PRODUCTO_EXPORTAR = 'productos.producto.exportar';

    public const VERSION_VER = 'productos.version.ver';

    public const VERSION_CREAR_BORRADOR = 'productos.version.crear_borrador';

    public const VERSION_CLONAR = 'productos.version.clonar';

    public const VERSION_EDITAR_BORRADOR = 'productos.version.editar_borrador';

    public const VERSION_ELIMINAR_BORRADOR = 'productos.version.eliminar_borrador';

    public const VERSION_VALIDAR = 'productos.version.validar';

    public const VERSION_SOLICITAR_PUBLICACION = 'productos.version.solicitar_publicacion';

    public const VERSION_PUBLICAR = 'productos.version.publicar';

    public const VERSION_RETIRAR = 'productos.version.retirar';

    public const SIMULACION_SIMULAR = 'productos.simulacion.simular';

    public const CALENDARIO_VER = 'productos.calendario.ver';

    public const CALENDARIO_GESTIONAR = 'productos.calendario.gestionar';

    public static function definiciones(): array
    {
        return [
            self::PRODUCTO_VER => ['descripcion' => 'Consultar productos crediticios'],
            self::PRODUCTO_CREAR => ['descripcion' => 'Crear productos crediticios', 'sensible' => true],
            self::PRODUCTO_EDITAR => ['descripcion' => 'Editar datos generales de un producto (no su configuración financiera)'],
            self::PRODUCTO_SUSPENDER => ['descripcion' => 'Suspender la originación de un producto', 'sensible' => true],
            self::PRODUCTO_REACTIVAR => ['descripcion' => 'Reactivar un producto suspendido', 'sensible' => true],
            self::PRODUCTO_RETIRAR => ['descripcion' => 'Retirar definitivamente un producto', 'sensible' => true],
            self::PRODUCTO_EXPORTAR => ['descripcion' => 'Exportar la configuración completa de una versión de producto'],
            self::VERSION_VER => ['descripcion' => 'Consultar versiones de producto y su configuración'],
            self::VERSION_CREAR_BORRADOR => ['descripcion' => 'Crear una versión borrador de un producto'],
            self::VERSION_CLONAR => ['descripcion' => 'Crear un borrador clonando una versión publicada'],
            self::VERSION_EDITAR_BORRADOR => ['descripcion' => 'Editar un borrador: parámetros, reglas de tasa, cargos, seguros y políticas'],
            self::VERSION_ELIMINAR_BORRADOR => ['descripcion' => 'Descartar una versión borrador'],
            self::VERSION_VALIDAR => ['descripcion' => 'Validar completitud y consistencia de un borrador'],
            self::VERSION_SOLICITAR_PUBLICACION => ['descripcion' => 'Solicitar la publicación de un borrador (autorización dual)', 'sensible' => true],
            self::VERSION_PUBLICAR => ['descripcion' => 'Publicar una versión de producto (vigente para créditos nuevos)', 'sensible' => true, 'dual' => true],
            self::VERSION_RETIRAR => ['descripcion' => 'Retirar una versión publicada no vigente', 'sensible' => true],
            self::SIMULACION_SIMULAR => ['descripcion' => 'Simular un crédito con la versión vigente de un producto'],
            self::CALENDARIO_VER => ['descripcion' => 'Consultar calendarios operativos y días inhábiles'],
            self::CALENDARIO_GESTIONAR => ['descripcion' => 'Crear y editar calendarios operativos y días inhábiles', 'sensible' => true],
        ];
    }
}
