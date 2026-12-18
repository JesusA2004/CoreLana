<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Cortes y reportes: catálogo/generación asíncrona y cortes con su detalle.
| Datos y operaciones vía /api/v1/reportes (cada acción vuelve a autorizar con su permiso).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('reportes')->name('web.reportes.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('indice')
        ->defaults('componente', 'reportes/Indice')->defaults('permiso', 'reportes.solicitud.ver_propias');
    Route::get('cortes', ControladorPagina::class)->name('cortes')
        ->defaults('componente', 'reportes/Cortes')->defaults('permiso', 'reportes.corte.ver');
});
