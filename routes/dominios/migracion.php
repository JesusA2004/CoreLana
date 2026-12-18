<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Migración desde el sistema anterior (docs/migracion.md).
| Datos y operaciones vía /api/v1/migracion; cada acción vuelve a autorizar con su permiso.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('migracion')->name('web.migracion.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('lotes')
        ->defaults('componente', 'migracion/Lotes')->defaults('permiso', 'migracion.lote.ver');
    Route::get('{lote}', ControladorPagina::class)->whereUuid('lote')->name('lote')
        ->defaults('componente', 'migracion/Lote')->defaults('permiso', 'migracion.lote.ver');
});
