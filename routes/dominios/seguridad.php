<?php

use App\Dominios\Seguridad\Http\Controladores\ControladorEmpresaActiva;
use App\Dominios\Seguridad\Http\Controladores\ControladorSesiones;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| Rutas web de Seguridad. La UI se construye después: por ahora el selector de empresa y el
| módulo de sesiones (JSON) para la sesión de navegador; la administración completa vive en la API.
*/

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
