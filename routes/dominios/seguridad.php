<?php

use App\Dominios\Seguridad\Http\Controladores\ControladorEmpresaActiva;
use App\Dominios\Seguridad\Http\Controladores\ControladorSesiones;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Laravel\Fortify\Http\Controllers\NewPasswordController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;

/*
| Rutas web de Seguridad. La UI se construye después: por ahora el selector de empresa y el
| módulo de sesiones (JSON) para la sesión de navegador; la administración completa vive en la API.
*/

// Recuperación de contraseña: se redeclaran las rutas POST de Fortify (mismo URI y nombre) para
// agregarles el límite `recuperar-contrasena` (5/min por correo+IP, 20/min por IP). docs/seguridad.md.
if (Features::enabled(Features::resetPasswords())) {
    Route::middleware(['guest:'.config('fortify.guard'), 'throttle:recuperar-contrasena'])->group(function () {
        Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
        Route::post('reset-password', [NewPasswordController::class, 'store'])->name('password.update');
    });
}

Route::middleware(['auth'])->group(function () {
    Route::post('empresa-activa', [ControladorEmpresaActiva::class, 'cambiar'])->name('seguridad.empresa_activa.cambiar');

    Route::prefix('seguridad')->name('seguridad.web.')->middleware(EstablecerContextoEmpresa::class)->group(function () {
        Route::get('sesiones', [ControladorSesiones::class, 'listarPropias'])->name('sesiones.listar');
        Route::post('sesiones/cerrar-todas', [ControladorSesiones::class, 'cerrarTodasPropias'])->name('sesiones.cerrar_todas');
        Route::post('sesiones/{sesion}/cerrar', [ControladorSesiones::class, 'cerrarPropia'])->whereUuid('sesion')->name('sesiones.cerrar');
        Route::delete('sesiones/{sesion}', [ControladorSesiones::class, 'eliminarPropia'])->whereUuid('sesion')->name('sesiones.eliminar');
        Route::delete('sesiones', [ControladorSesiones::class, 'eliminarCerradasPropias'])->name('sesiones.eliminar_cerradas');
        Route::get('usuarios/{usuario}/sesiones', [ControladorSesiones::class, 'listarUsuario'])->whereUuid('usuario')->name('usuarios.sesiones.listar');
        Route::post('usuarios/{usuario}/sesiones/cerrar-todas', [ControladorSesiones::class, 'cerrarTodasUsuario'])->whereUuid('usuario')->name('usuarios.sesiones.cerrar_todas');
        Route::post('usuarios/{usuario}/sesiones/{sesion}/cerrar', [ControladorSesiones::class, 'cerrarUsuario'])->whereUuid(['usuario', 'sesion'])->name('usuarios.sesiones.cerrar');
    });
});

// Pantallas (Inertia) de administración de Seguridad. Solo verifican el permiso de la pantalla;
// cada operación vuelve a autorizar en /api/v1/seguridad.
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('seguridad')->name('web.seguridad.')->group(function () {
    Route::get('usuarios', ControladorPagina::class)->name('usuarios')
        ->defaults('componente', 'seguridad/Usuarios')->defaults('permiso', 'seguridad.asignacion.ver');
    Route::get('roles', ControladorPagina::class)->name('roles')
        ->defaults('componente', 'seguridad/Roles')->defaults('permiso', 'seguridad.rol.ver');
    Route::get('asignaciones', ControladorPagina::class)->name('asignaciones')
        ->defaults('componente', 'seguridad/Asignaciones')->defaults('permiso', 'seguridad.asignacion.ver');
    Route::get('limites', ControladorPagina::class)->name('limites')
        ->defaults('componente', 'seguridad/Limites')->defaults('permiso', 'seguridad.limite.ver');
    Route::get('delegaciones', ControladorPagina::class)->name('delegaciones')
        ->defaults('componente', 'seguridad/Delegaciones')->defaults('permiso', 'seguridad.delegacion.ver');
});
