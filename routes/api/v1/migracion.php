<?php

use App\Dominios\Migracion\Http\Controladores\LotesMigracionControlador as C;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Migración desde el sistema anterior (/api/v1/migracion/..., nombre api.v1.migracion.*).
| Ver docs/migracion.md §6. Cada acción verifica su permiso (Permisos.php); autorizar exige otra persona;
| aplicar y revertir requieren Idempotency-Key. Las etapas pesadas corren en cola con progreso visible.
*/
Route::prefix('migracion')->name('migracion.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::get('plantillas', [C::class, 'plantillas'])->name('plantillas');
        Route::get('mapeos', [C::class, 'mapeos'])->name('mapeos.index');
        Route::put('mapeos', [C::class, 'guardarMapeos'])->name('mapeos.guardar');

        Route::get('lotes', [C::class, 'index'])->name('lotes.index');
        Route::post('lotes', [C::class, 'store'])->name('lotes.store');
        Route::get('lotes/{lote}', [C::class, 'show'])->whereUuid('lote')->name('lotes.show');
        Route::get('lotes/{lote}/filas', [C::class, 'filas'])->whereUuid('lote')->name('lotes.filas');
        Route::post('lotes/{lote}/validar', [C::class, 'validar'])->whereUuid('lote')->name('lotes.validar');
        Route::post('lotes/{lote}/simular', [C::class, 'simular'])->whereUuid('lote')->name('lotes.simular');
        Route::post('lotes/{lote}/autorizar', [C::class, 'autorizarLote'])->whereUuid('lote')->name('lotes.autorizar');
        Route::post('lotes/{lote}/aplicar', [C::class, 'aplicar'])->whereUuid('lote')->name('lotes.aplicar');
        Route::post('lotes/{lote}/revertir', [C::class, 'revertir'])->whereUuid('lote')->name('lotes.revertir');
        Route::post('lotes/{lote}/conciliar', [C::class, 'conciliar'])->whereUuid('lote')->name('lotes.conciliar');
        Route::get('lotes/{lote}/conciliacion', [C::class, 'conciliacion'])->whereUuid('lote')->name('lotes.conciliacion');
        Route::get('lotes/{lote}/conciliacion/exportar', [C::class, 'exportarConciliacion'])->whereUuid('lote')->name('lotes.conciliacion.exportar');
    });
