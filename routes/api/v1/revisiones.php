<?php

use App\Dominios\Revisiones\Http\Controladores\BandejaControlador;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Revisiones (bandeja de mesa de control). Prefijo /api/v1/revisiones, nombre api.v1.revisiones.*
| Sanctum + contexto de empresa. Cada acción verifica su permiso (app/Dominios/Revisiones/Permisos.php);
| resolver y descartar exigen Idempotency-Key. Ver docs/revisiones.md.
*/
Route::middleware(['auth:sanctum'])
    ->prefix('revisiones')
    ->name('revisiones.')
    ->group(function () {
        Route::get('casos', [BandejaControlador::class, 'index'])->name('casos.index');
        Route::get('casos/{caso}', [BandejaControlador::class, 'show'])->name('casos.show');
        Route::post('casos/{caso}/asignar', [BandejaControlador::class, 'asignar'])->name('casos.asignar');
        Route::post('casos/{caso}/tomar', [BandejaControlador::class, 'tomar'])->name('casos.tomar');
        Route::post('casos/{caso}/resolver', [BandejaControlador::class, 'resolver'])->name('casos.resolver');
        Route::post('casos/{caso}/descartar', [BandejaControlador::class, 'descartar'])->name('casos.descartar');

        Route::get('metricas', [BandejaControlador::class, 'metricas'])->name('metricas');
        Route::get('exportar', [BandejaControlador::class, 'exportar'])->name('exportar');

        Route::get('tipos', [BandejaControlador::class, 'tipos'])->name('tipos.index');
        Route::put('tipos/{tipo}/sla', [BandejaControlador::class, 'configurarSla'])->name('tipos.sla');
        Route::post('conciliar', [BandejaControlador::class, 'conciliar'])->name('conciliar');
    });
