<?php

use App\Dominios\Seguridad\Http\Controladores\ControladorAsignaciones;
use App\Dominios\Seguridad\Http\Controladores\ControladorBajasUsuario;
use App\Dominios\Seguridad\Http\Controladores\ControladorDelegaciones;
use App\Dominios\Seguridad\Http\Controladores\ControladorDirectorioUsuarios;
use App\Dominios\Seguridad\Http\Controladores\ControladorLimites;
use App\Dominios\Seguridad\Http\Controladores\ControladorRoles;
use App\Dominios\Seguridad\Http\Controladores\ControladorSesiones;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| Administración de Seguridad (docs/seguridad.md, docs/permisos.md). /api/v1/seguridad/..., nombre api.v1.seguridad.*
| Cada acción verifica su permiso con el Autorizador (y el ámbito del usuario titular).
*/

Route::prefix('seguridad')->name('seguridad.')->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->group(function () {
    // Módulo de sesiones — propias.
    Route::get('sesiones', [ControladorSesiones::class, 'listarPropias'])->name('sesiones.listar');
    Route::post('sesiones/cerrar-todas', [ControladorSesiones::class, 'cerrarTodasPropias'])->name('sesiones.cerrar_todas');
    Route::post('sesiones/{sesion}/cerrar', [ControladorSesiones::class, 'cerrarPropia'])->whereUuid('sesion')->name('sesiones.cerrar');
    Route::delete('sesiones/{sesion}', [ControladorSesiones::class, 'eliminarPropia'])->whereUuid('sesion')->name('sesiones.eliminar');
    Route::delete('sesiones', [ControladorSesiones::class, 'eliminarCerradasPropias'])->name('sesiones.eliminar_cerradas');

    // Directorio de usuarios (asignar casos, elegir gestor/coordinadora, mostrar nombres).
    Route::get('usuarios', [ControladorDirectorioUsuarios::class, 'listar'])->name('usuarios.listar');

    // Usuarios: sesiones de otro usuario, baja/reactivación y roles.
    Route::prefix('usuarios/{usuario}')->whereUuid('usuario')->name('usuarios.')->group(function () {
        Route::get('sesiones', [ControladorSesiones::class, 'listarUsuario'])->name('sesiones.listar');
        Route::post('sesiones/cerrar-todas', [ControladorSesiones::class, 'cerrarTodasUsuario'])->name('sesiones.cerrar_todas');
        Route::post('sesiones/{sesion}/cerrar', [ControladorSesiones::class, 'cerrarUsuario'])->whereUuid('sesion')->name('sesiones.cerrar');
        Route::delete('sesiones/{sesion}', [ControladorSesiones::class, 'eliminarUsuario'])->whereUuid('sesion')->name('sesiones.eliminar');
        Route::delete('sesiones', [ControladorSesiones::class, 'eliminarCerradasUsuario'])->name('sesiones.eliminar_cerradas');

        Route::post('baja', [ControladorBajasUsuario::class, 'baja'])->name('baja');
        Route::post('reactivar', [ControladorBajasUsuario::class, 'reactivar'])->name('reactivar');

        Route::get('roles', [ControladorRoles::class, 'rolesUsuario'])->name('roles.listar');
        Route::post('roles', [ControladorRoles::class, 'asignar'])->name('roles.asignar');
        Route::delete('roles/{rol}', [ControladorRoles::class, 'retirar'])->where('rol', '[a-z0-9_]+')->name('roles.retirar');
    });

    // Catálogo de permisos y roles de la empresa.
    Route::get('permisos', [ControladorRoles::class, 'permisos'])->name('permisos.listar');
    Route::get('roles', [ControladorRoles::class, 'listar'])->name('roles.listar');
    Route::post('roles', [ControladorRoles::class, 'crear'])->name('roles.crear');
    Route::get('roles/{rol}', [ControladorRoles::class, 'mostrar'])->where('rol', '[a-z0-9_]+')->name('roles.mostrar');
    Route::put('roles/{rol}', [ControladorRoles::class, 'editar'])->where('rol', '[a-z0-9_]+')->name('roles.editar');
    Route::delete('roles/{rol}', [ControladorRoles::class, 'eliminar'])->where('rol', '[a-z0-9_]+')->name('roles.eliminar');

    // Asignaciones organizacionales.
    Route::get('asignaciones', [ControladorAsignaciones::class, 'listar'])->name('asignaciones.listar');
    Route::post('asignaciones', [ControladorAsignaciones::class, 'crear'])->name('asignaciones.crear');
    Route::patch('asignaciones/{asignacion}', [ControladorAsignaciones::class, 'editar'])->whereUuid('asignacion')->name('asignaciones.editar');
    Route::delete('asignaciones/{asignacion}', [ControladorAsignaciones::class, 'revocar'])->whereUuid('asignacion')->name('asignaciones.revocar');

    // Límites de autorización por monto.
    Route::get('limites', [ControladorLimites::class, 'listar'])->name('limites.listar');
    Route::post('limites', [ControladorLimites::class, 'crear'])->name('limites.crear');
    Route::put('limites/{limite}', [ControladorLimites::class, 'editar'])->whereUuid('limite')->name('limites.editar');
    Route::delete('limites/{limite}', [ControladorLimites::class, 'eliminar'])->whereUuid('limite')->name('limites.eliminar');

    // Delegaciones temporales.
    Route::get('delegaciones', [ControladorDelegaciones::class, 'listar'])->name('delegaciones.listar');
    Route::post('delegaciones', [ControladorDelegaciones::class, 'crear'])->name('delegaciones.crear');
    Route::delete('delegaciones/{delegacion}', [ControladorDelegaciones::class, 'revocar'])->whereUuid('delegacion')->name('delegaciones.revocar');
});
