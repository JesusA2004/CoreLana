<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Seguridad.
 * La gestión de planes/suscripciones de plataforma es exclusiva del superadministrador (sin permiso de empresa).
 */
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        return [
            'seguridad.usuario.ver' => ['descripcion' => 'Consultar usuarios de la empresa'],
            'seguridad.usuario.crear' => ['descripcion' => 'Crear usuarios', 'sensible' => true],
            'seguridad.usuario.editar' => ['descripcion' => 'Editar usuarios', 'sensible' => true],
            'seguridad.usuario.bloquear' => ['descripcion' => 'Bloquear usuarios', 'sensible' => true],
            'seguridad.usuario.desbloquear' => ['descripcion' => 'Desbloquear usuarios', 'sensible' => true],
            'seguridad.usuario.exportar' => ['descripcion' => 'Exportar usuarios'],

            'seguridad.rol.ver' => ['descripcion' => 'Consultar roles'],
            'seguridad.rol.crear' => ['descripcion' => 'Crear roles', 'sensible' => true],
            'seguridad.rol.editar' => ['descripcion' => 'Editar roles y sus permisos', 'sensible' => true],
            'seguridad.rol.eliminar' => ['descripcion' => 'Eliminar roles', 'sensible' => true],
            'seguridad.rol.asignar' => ['descripcion' => 'Asignar roles a usuarios', 'sensible' => true],

            'seguridad.permiso.ver' => ['descripcion' => 'Consultar el catálogo de permisos'],

            'seguridad.asignacion.ver' => ['descripcion' => 'Consultar asignaciones organizacionales'],
            'seguridad.asignacion.crear' => ['descripcion' => 'Asignar usuarios a empresa/región/zona/sucursal/nodo/caja', 'sensible' => true],
            'seguridad.asignacion.revocar' => ['descripcion' => 'Revocar asignaciones organizacionales', 'sensible' => true],

            'seguridad.limite.ver' => ['descripcion' => 'Consultar límites de autorización por monto'],
            'seguridad.limite.crear' => ['descripcion' => 'Crear límites de autorización', 'sensible' => true],
            'seguridad.limite.editar' => ['descripcion' => 'Editar límites de autorización', 'sensible' => true],
            'seguridad.limite.eliminar' => ['descripcion' => 'Desactivar límites de autorización', 'sensible' => true],

            'seguridad.delegacion.ver' => ['descripcion' => 'Consultar delegaciones'],
            'seguridad.delegacion.crear' => ['descripcion' => 'Delegar permisos temporalmente', 'sensible' => true],
            'seguridad.delegacion.revocar' => ['descripcion' => 'Revocar delegaciones', 'sensible' => true],

            'seguridad.solicitud_autorizacion.ver' => ['descripcion' => 'Consultar solicitudes de autorización'],
            'seguridad.solicitud_autorizacion.cancelar' => ['descripcion' => 'Cancelar solicitudes de autorización propias'],

            'seguridad.sesion.ver' => ['descripcion' => 'Consultar sesiones/tokens de otros usuarios'],
            'seguridad.sesion.revocar' => ['descripcion' => 'Revocar sesiones/tokens de otros usuarios', 'sensible' => true],

            'seguridad.bitacora.ver' => ['descripcion' => 'Consultar la bitácora de auditoría'],
            'seguridad.bitacora.exportar' => ['descripcion' => 'Exportar la bitácora de auditoría', 'sensible' => true],
        ];
    }
}
