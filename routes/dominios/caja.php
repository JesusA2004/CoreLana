<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Caja. Solo renderizan la página tras verificar su permiso;
| los datos y operaciones viajan por /api/v1/caja (cookie Sanctum SPA + Idempotency-Key).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('caja')->name('web.caja.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('mi_caja')
        ->defaults('componente', 'caja/MiCaja')->defaults('permiso', 'caja.caja.ver');
    Route::get('recepcion', ControladorPagina::class)->name('recepcion')
        ->defaults('componente', 'caja/Recepcion')->defaults('permiso', 'caja.entrega.ver');
    Route::get('bovedas', ControladorPagina::class)->name('bovedas')
        ->defaults('componente', 'caja/Bovedas')->defaults('permiso', 'caja.boveda.ver');
});
