<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de la cuenta del usuario: tablero de inicio y "Mis sesiones".
| El tablero no exige un permiso propio: cada tarjeta se muestra solo si el usuario tiene el
| permiso de su endpoint (y el endpoint vuelve a autorizar).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->group(function () {
    Route::get('inicio', ControladorPagina::class)->name('web.inicio')
        ->defaults('componente', 'inicio/Tablero');
    Route::get('cuenta/sesiones', ControladorPagina::class)->name('web.cuenta.sesiones')
        ->defaults('componente', 'cuenta/MisSesiones')->defaults('permiso', 'seguridad.sesion.ver_propias');
});
