<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Gastos: listado/captura/flujo y resumen de costos.
| Datos y operaciones vía /api/v1/gastos (pagar y reversar con Idempotency-Key).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('gastos')->name('web.gastos.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('indice')
        ->defaults('componente', 'gastos/Indice')->defaults('permiso', 'gastos.gasto.ver');
    Route::get('resumen', ControladorPagina::class)->name('resumen')
        ->defaults('componente', 'gastos/Resumen')->defaults('permiso', 'gastos.reporte.ver');
});
