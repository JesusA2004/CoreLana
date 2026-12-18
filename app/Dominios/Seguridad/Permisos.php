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
            'seguridad.usuario.dar_de_baja' => ['descripcion' => 'Dar de baja usuarios (revoca accesos, sesiones, tokens, push y asignaciones)', 'sensible' => true],
            'seguridad.usuario.reactivar' => ['descripcion' => 'Reactivar usuarios dados de baja (sin revivir sesiones)', 'sensible' => true],

            'seguridad.rol.ver' => ['descripcion' => 'Consultar roles'],
            'seguridad.rol.crear' => ['descripcion' => 'Crear roles', 'sensible' => true],
            'seguridad.rol.editar' => ['descripcion' => 'Editar roles y sus permisos', 'sensible' => true],
            'seguridad.rol.eliminar' => ['descripcion' => 'Eliminar roles', 'sensible' => true],
            'seguridad.rol.asignar' => ['descripcion' => 'Asignar roles a usuarios', 'sensible' => true],
            'seguridad.rol.retirar' => ['descripcion' => 'Retirar roles a usuarios', 'sensible' => true],

            'seguridad.permiso.ver' => ['descripcion' => 'Consultar el catálogo de permisos'],

            'seguridad.asignacion.ver' => ['descripcion' => 'Consultar asignaciones organizacionales'],
            'seguridad.asignacion.crear' => ['descripcion' => 'Asignar usuarios a empresa/región/zona/sucursal/nodo/caja', 'sensible' => true],
            'seguridad.asignacion.editar' => ['descripcion' => 'Cambiar la vigencia de asignaciones organizacionales', 'sensible' => true],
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

            // Módulo de sesiones: *_propias = autoservicio (todos los roles base); *_todas = administración en su ámbito.
            'seguridad.sesion.ver_propias' => ['descripcion' => 'Consultar mis sesiones web y de app'],
            'seguridad.sesion.cerrar_propias' => ['descripcion' => 'Cerrar mis sesiones (una o todas)'],
            'seguridad.sesion.eliminar_propias' => ['descripcion' => 'Eliminar registros de mis sesiones cerradas'],
            'seguridad.sesion.ver_todas' => ['descripcion' => 'Consultar las sesiones de los usuarios de su ámbito (IP completa)'],
            'seguridad.sesion.cerrar_todas' => ['descripcion' => 'Cerrar sesiones de usuarios de su ámbito', 'sensible' => true],
            'seguridad.sesion.eliminar_todas' => ['descripcion' => 'Eliminar registros de sesiones cerradas de usuarios de su ámbito', 'sensible' => true],

            // La bitácora de auditoría es del dominio Auditoría (`auditoria.bitacora.*`). Los antiguos
            // `seguridad.bitacora.ver/exportar` (sin endpoint) se retiraron: en bases ya sincronizadas
            // quedan como huérfanos y se borran con `corelana:permisos:sincronizar --eliminar-huerfanos`.
        ];
    }
}
