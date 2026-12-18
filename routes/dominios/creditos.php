<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Créditos: cartera y ficha del crédito. Datos vía /api/v1/creditos.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('creditos')->name('web.creditos.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('indice')
        ->defaults('componente', 'creditos/Indice')->defaults('permiso', 'creditos.credito.ver');
    Route::get('{credito}', ControladorPagina::class)->whereUuid('credito')->name('mostrar')
        ->defaults('componente', 'creditos/Mostrar')->defaults('permiso', 'creditos.credito.ver');
});
