<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Rutas y campo: mapa en vivo, rotaciones y coberturas del volante.
| El prefijo web es /rutas; la API vive en /api/v1/rutas.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('rutas')->name('web.rutas.')->group(function () {
    Route::get('mapa', ControladorPagina::class)->name('mapa')
        ->defaults('componente', 'rutas/Mapa')->defaults('permiso', 'rutas.ubicacion.ver_equipo');
    Route::get('rotaciones', ControladorPagina::class)->name('rotaciones')
        ->defaults('componente', 'rutas/Rotaciones')->defaults('permiso', 'rutas.rotacion.ver');
    Route::get('coberturas', ControladorPagina::class)->name('coberturas')
        ->defaults('componente', 'rutas/Coberturas')->defaults('permiso', 'rutas.cobertura.ver');
});
