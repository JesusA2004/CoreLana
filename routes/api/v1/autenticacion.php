<?php

use App\Dominios\Seguridad\Http\Controladores\ControladorPerfil;
use App\Dominios\Seguridad\Http\Controladores\ControladorSesiones;
use App\Dominios\Seguridad\Http\Controladores\ControladorTokens;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| Autenticación de apps (Sanctum, token ligado a empresa + dispositivo). Ver docs/api.md.
| Se carga dentro de /api/v1 con nombre api.v1.*
*/

Route::prefix('autenticacion')->name('autenticacion.')->group(function () {
    // 5/min por correo+IP y 20/min por IP (limitador `login-api`, FortifyServiceProvider); el bloqueo
    // temporal por cuenta lo aplica el controlador. docs/seguridad.md, "Inicio de sesión".
    Route::post('token', [ControladorTokens::class, 'emitir'])->middleware('throttle:login-api')->name('token.emitir');

    Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->group(function () {
        Route::delete('token', [ControladorTokens::class, 'cerrar'])->name('token.cerrar');
        Route::post('token/empresa', [ControladorTokens::class, 'cambiarEmpresa'])->middleware('throttle:20,1')->name('token.cambiar_empresa');
        // Compatibilidad con las apps: equivalen a GET /seguridad/sesiones y POST /seguridad/sesiones/{uuid}/cerrar.
        Route::get('sesiones', [ControladorSesiones::class, 'listarPropias'])->name('sesiones.listar');
        Route::delete('sesiones/{sesion}', [ControladorSesiones::class, 'cerrarPropia'])->whereUuid('sesion')->name('sesiones.revocar');
    });
});

Route::get('yo', [ControladorPerfil::class, 'mostrar'])
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->name('yo');
