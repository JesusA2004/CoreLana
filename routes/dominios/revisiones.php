<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de la bandeja de revisiones (mesa de control). La pantalla se abre con
| CUALQUIERA de los permisos de visibilidad de la bandeja (propia, sucursal o todas): la API
| filtra después qué casos ve cada quien (VisibilidadBandeja).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->name('web.revisiones.')->group(function () {
    Route::get('revisiones', ControladorPagina::class)->name('bandeja')
        ->defaults('componente', 'revisiones/Bandeja')
        ->defaults('alguno', ['revisiones.bandeja.ver_propia', 'revisiones.bandeja.ver_sucursal', 'revisiones.bandeja.ver_todas']);
});
